<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Classes\eHealth\Api\Responses\Collections\CompositionDetails;
use App\Classes\eHealth\Api\Responses\Collections\CompositionGetMany;
use App\Classes\eHealth\Api\Responses\Collections\EhealthCodeableConcept;
use App\Classes\eHealth\EHealth;
use App\Contracts\SignatureProvider;
use App\Dto\Composition\Model as CompositionData;
use App\Dto\Composition\SubmissionSnapshot;
use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionType;
use App\Enums\Preperson\Status as PrepersonStatus;
use App\Events\EHealthSubmissionUpdated;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Jobs\ProcessComposition;
use App\Livewire\Components\SubmissionStatus;
use App\Livewire\Composition\CompositionCreateNewborn;
use App\Livewire\Composition\CompositionCreateTempDisability;
use App\Livewire\Composition\CompositionView;
use App\Livewire\EncounterPackage\EncounterPackageEdit;
use App\Livewire\Person\PersonPicker;
use App\Livewire\Person\Records\PatientCompositions;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\CompositionLink;
use App\Models\MergeRequest;
use App\Models\Person\Person;
use App\Models\User;
use App\Policies\CompositionPolicy;
use App\Repositories\MedicalEvents\Repository;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class CompositionWorkflowTest extends TestCase
{
    use CompositionTestFixtures;
    use RefreshCompositionDatabase;
    use StoresCompositionDocuments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSignatureService('signed');
    }

    private function runWorker(string $id): ProcessComposition
    {
        $batch = Bus::batched(fn($batch) => $batch->jobs->first() instanceof ProcessComposition
            && $batch->jobs->first()->operation->remoteJobId === $id)->sole();
        $worker = $batch->jobs->first()->withFakeQueueInteractions();
        $worker->withFakeBatch(options: $batch->options);
        ob_start();
        try {
            app(\Illuminate\Pipeline\Pipeline::class)->send($worker)->through($worker->middleware())
                ->then(static fn(ProcessComposition $job) => $job->handle());
        } finally {
            ob_end_clean();
        }

        return $worker;
    }

    public function test_mother_card_creates_for_the_newborn_and_either_card_can_resume(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $mother] = $this->compositionFixture();
        $baby = $this->compositionPreperson();
        $encounter = (string) Str::uuid();
        $method = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([['id' => $method, 'type' => 'OTP']])),
            '*/composition' => Http::response(['data' => ['id' => 'birth-job', 'status' => 'PENDING']]),
            '*' => Http::response([]),
        ]);

        $source = Livewire::test(CompositionCreateNewborn::class, ['legalEntity' => $legalEntity, 'person' => $mother])
            ->set('counterpartQuery', 'Невідомий')->call('searchCounterpart')->assertSee($baby->fullName)
            ->call('selectNewborn', $baby->id)->call('selectEncounter', $encounter)
            ->call('selectAuthMethod', $method)
            ->set('form.newbornBirthDate', '01.09.2026')->set('form.newbornSex', 'MALE')
            ->call('create')->assertHasNoErrors();
        $this->followCompositionRedirect($source)->assertSet('asyncJobId', 'birth-job')
            ->assertSet('form.subjectUuid', $baby->uuid)->assertSet('form.sectionFocusUuid', $mother->uuid);

        Http::assertSent(static function ($request) use ($baby, $mother, $employee, $method) {
            $body = $request->data();

            return $request->method() === 'POST'
                && data_get($body, 'subject.value') === $baby->uuid
                && data_get($body, 'subject.type.coding.0.code') === 'preperson'
                && data_get($body, 'section.focus.value') === $mother->uuid
                && data_get($body, 'section.focus.type.coding.0.code') === 'person'
                && data_get($body, 'author.value') === $employee->uuid
                && data_get($body, 'event.0.period') === ['start' => '2026-09-01T00:00:01Z', 'end' => null]
                && data_get($body, 'extension.0') === ['valueCode' => 'INFORM_WITH', 'valueUuid' => $method]
                && data_get($body, 'extension.1.valueDate') === '2026-09-01';
        });
        $this->assertSame($baby->id, CompositionLink::whereHref(CompositionLink::jobHref('birth-job'))->firstOrFail()->composition->prepersonId);
        foreach (['person' => $mother, 'preperson' => $baby] as $key => $patient) {
            Livewire::withQueryParams(['job' => 'birth-job'])->test(CompositionCreateNewborn::class, [
                'legalEntity' => $legalEntity, $key => $patient,
            ])->assertSet('isReadonly', true)->assertSeeHtml('wire:click="checkStatus"')->assertDontSeeHtml('wire:poll')
                ->assertSee($baby->fullName)->assertDontSeeHtml('wire:click="create"');
        }
        Livewire::withQueryParams(['job' => 'birth-job'])->test(CompositionCreateNewborn::class, [
            'legalEntity' => $legalEntity, 'preperson' => $this->compositionPreperson(),
        ])->assertNotFound();
    }

    public function test_creation_requires_an_eligible_author_and_listing_requires_search_permission(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture(
            ['composition:create', 'patient_summary:read'],
            'ehealth',
        );
        $this->fakeEHealth([]);
        $this->get(route('persons.compositions.newborn.create', compact('legalEntity', 'person')))->assertOk();
        $wizard = Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'person'));
        $employee->update(['position' => 'P56']);
        $this->get(route('persons.compositions.newborn.create', compact('legalEntity', 'person')))->assertForbidden();
        $wizard->call('create')->assertForbidden();
        $this->get(route('persons.compositions', compact('legalEntity', 'person')))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_preperson_creation_routes_check_the_status_of_the_bound_patient(): void
    {
        ['legalEntity' => $legalEntity] = $this->compositionFixture(guard: 'ehealth');
        $preperson = $this->compositionPreperson();
        $this->fakeEHealth(['*/encounters*' => Http::response($this->eHealthBody([]))]);
        $routes = ['prepersons.compositions.newborn.create', 'prepersons.compositions.temp-disability.create'];
        foreach ($routes as $route) {
            $this->get(route($route, compact('legalEntity', 'preperson')))->assertOk();
        }

        $preperson->update(['status' => PrepersonStatus::INACTIVE]);
        $this->get(route('prepersons.compositions', compact('legalEntity', 'preperson')))->assertOk();
        foreach ($routes as $route) {
            $this->get(route($route, compact('legalEntity', 'preperson')))->assertNotFound();
        }
    }

    public function test_patient_picker_searches_registered_patients_and_only_accepts_current_results(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture(['composition:create', 'person:read']);
        $this->fakeEHealth([]);
        $picker = Livewire::test(PersonPicker::class, compact('legalEntity'))
            ->set('form.firstName', 'Пацієнт')->set('form.lastName', 'Якийсь')->set('form.birthDate', '23.02.2001')
            ->call('searchForPerson')->assertHasNoErrors()->assertSee($person->fullName)
            ->call('select', (string) $person->id)->assertDispatched('person-selected', id: $person->id);
        $picker->call('resetFilters')->assertSet('patients', [])->call('select', (string) $person->id)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_picker_saves_only_the_selected_registry_result_and_returns_its_local_id(): void
    {
        ['legalEntity' => $legalEntity] = $this->compositionFixture(['composition:create', 'person:read']);
        $result = [
            'id' => (string) Str::uuid(), 'birth_date' => '1980-04-02', 'birth_country' => 'UA',
            'birth_settlement' => 'Київ', 'gender' => 'FEMALE',
            'names' => [['language' => 'uk', 'first_name' => 'Олена', 'last_name' => 'Кравчук']],
        ];
        $other = array_replace($result, ['id' => (string) Str::uuid()]);
        $this->fakeEHealth(['*/v2/persons?*' => Http::response($this->eHealthBody([$result, $other]))]);
        $picker = Livewire::test(PersonPicker::class, compact('legalEntity'))
            ->set('form.firstName', 'Олена')->set('form.lastName', 'Кравчук')->set('form.birthDate', '02.04.1980')
            ->call('searchForPerson')->assertHasNoErrors()->assertSee('Кравчук Олена');
        $this->assertFalse(Person::whereUuid($result['id'])->exists());
        $picker->call('select', $result['id']);
        $person = Person::whereUuid($result['id'])->sole();
        $picker->assertDispatched('person-selected', id: $person->id);
        $this->assertSame('Кравчук Олена', $person->fullName);
        $this->assertFalse(Person::whereUuid($other['id'])->exists());
        Http::assertSentCount(1);
    }

    public function test_caregiver_drawer_only_shows_active_representatives_while_permitted(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person, 'user' => $user] = $this->compositionFixture([
            'composition:create', 'person:read', 'confidant_person_relationship:read',
        ]);
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        foreach (['Активна' => now()->addDay(), 'Колишня' => now()->subDay()] as $name => $end) {
            $adult = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'FEMALE', 'birth_date' => '1980-01-01']);
            $adult->names()->create(['language' => 'uk', 'last_name' => $name, 'first_name' => 'Олена']);
            $person->confidantPersons()->create(['uuid' => (string) Str::uuid(), 'person_id' => $adult->id, 'active_to' => $end->toDateString()]);
        }
        $wizard = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter['id'])->set('form.category', 'CHILD_CARE')->set('showCounterpartSearch', true)
            ->assertSeeLivewire(PersonPicker::class)->assertSee('Активна')->assertDontSee('Колишня')
            ->call('selectCaregiver', $person->id)->assertSet('showCounterpartSearch', true)
            ->assertSee(__('compositions.errors.invalid_caregiver'))->assertSet('form.sectionFocusUuid', '');
        $user->revokePermissionTo('confidant_person_relationship:read');
        $wizard->call('$refresh')->assertDontSee('Активна');
    }

    public function test_revoking_patient_search_hides_previous_matches_and_prevents_mother_selection(): void
    {
        ['legalEntity' => $legalEntity, 'user' => $user, 'person' => $mother] = $this->compositionFixture(['composition:create', 'person:read']);
        $preperson = $this->compositionPreperson();
        $this->fakeEHealth([]);
        $wizard = Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'preperson'))
            ->set('counterpartQuery', $mother->uuid)->call('searchCounterpart')->assertSee($mother->fullName);

        $user->revokePermissionTo('person:read');
        $wizard->call('$refresh')->assertDontSee($mother->fullName)
            ->call('searchCounterpart')->assertSee(__('patients.policy.view_any'))
            ->call('selectMother', $mother->id)->assertOk()->assertSee(__('patients.policy.view_any'))
            ->assertSet('form.sectionFocusUuid', '')->assertSet('motherFullName', '')
            ->assertSet('form.subjectUuid', $preperson->uuid)->assertSet('counterpartQuery', $mother->uuid);
        Http::assertNothingSent();
    }

    public function test_newborn_search_and_selection_require_read_access_even_when_medical_events_are_allowed(): void
    {
        ['legalEntity' => $legalEntity, 'user' => $user, 'person' => $person] = $this->compositionFixture(['composition:create', 'patient_summary:read']);
        $baby = $this->compositionPreperson();
        $user->roles->sole()->syncPermissions(['composition:create']);
        $user->revokePermissionTo('preperson:read');
        $this->actingAs($user->fresh());
        $this->assertTrue(auth()->user()->can('createMedicalEvents', $baby));
        $this->fakeEHealth([]);

        Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'person'))
            ->set('counterpartQuery', $baby->uuid)->call('searchCounterpart')
            ->assertSee(__('patients.policy.view_any'))->assertDontSee($baby->fullName)
            ->call('selectNewborn', $baby->id)->assertOk()->assertSee(__('preperson.policy.view'))
            ->assertSet('form.subjectUuid', '')->assertSet('newbornFullName', '')
            ->assertSet('form.sectionFocusUuid', $person->uuid)->assertSet('counterpartQuery', $baby->uuid);
        Http::assertNothingSent();
    }

    public function test_inactive_newborn_is_not_offered_or_selectable_from_the_mothers_card(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $baby = $this->compositionPreperson();
        $baby->update(['status' => PrepersonStatus::INACTIVE]);
        $this->fakeEHealth([]);

        Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'person'))
            ->set('counterpartQuery', $baby->uuid)->call('searchCounterpart')->assertDontSee($baby->fullName)
            ->call('selectNewborn', $baby->id)->assertOk()
            ->assertSee(__('preperson.policy.create_medical_events'))
            ->assertSet('form.subjectUuid', '')->assertSet('newbornFullName', '')
            ->assertSet('form.sectionFocusUuid', $person->uuid)->assertSet('counterpartQuery', $baby->uuid);
        Http::assertNothingSent();
    }

    public function test_newborn_deactivated_after_selection_cannot_receive_a_conclusion(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $baby = $this->compositionPreperson();
        $encounter = (string) Str::uuid();
        $method = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([['id' => $method, 'type' => 'OTP']])),
        ]);

        $wizard = Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'person'))
            ->call('selectNewborn', $baby->id)->call('selectEncounter', $encounter)->call('selectAuthMethod', $method)
            ->set('form.newbornBirthDate', '01.09.2026');
        $baby->update(['status' => PrepersonStatus::INACTIVE]);
        $wizard->call('create')->assertNotFound();
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
    }

    public function test_picker_loads_another_remote_page_after_an_ineligible_page_and_keeps_historical_labels(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $dictionaries = Cache::get(BasicDictionary::KEY);
        $key = array_search('eHealth/encounter_classes', array_column($dictionaries, 'name'), true);
        $dictionaries[$key]['values'] = [
            ['code' => 'AMB', 'description' => 'Original wording', 'inserted_at' => '2025-01-01', 'is_active' => false],
            ['code' => 'AMB', 'description' => 'New wording', 'inserted_at' => '2026-10-01', 'is_active' => true],
        ];
        Cache::forever(BasicDictionary::KEY, $dictionaries);
        $other = $this->compositionEncounter((string) Str::uuid(), (string) Str::uuid());
        $eligible = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEHealth([
            "*/$person->uuid/encounters?*" => Http::sequence()
                ->push(['data' => [$other], 'paging' => ['page_number' => 1, 'total_pages' => 2]])
                ->push(['data' => [$eligible], 'paging' => ['page_number' => 2, 'total_pages' => 2]]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
        ]);

        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->assertDontSee($other['id'])->assertSee('loadMoreEncounters')->assertSet('nextEncounterPage', 2)
            ->call('loadMoreEncounters')->assertSee($eligible['id'])->assertSee('Original wording')
            ->assertSet('nextEncounterPage', null)->call('selectEncounter', $eligible['id'])
            ->assertSet('form.encounterUuid', $eligible['id'])->assertSee('Original wording');
        Http::assertSent(fn($request) => (int) ($request['page'] ?? 0) === 2 && $request['managing_organization_id'] === $legalEntity->uuid);
    }

    public function test_failed_encounter_page_can_be_retried_without_losing_previous_choices(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $first = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $second = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEHealth([
            '*/encounters?*' => Http::sequence()
                ->push(['data' => [$first], 'paging' => ['page_number' => 1, 'total_pages' => 2]])
                ->pushStatus(502)
                ->push($this->eHealthBody([$second])),
        ]);

        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('loadMoreEncounters')->assertSee($first['id'])->assertSet('nextEncounterPage', 2)
            ->call('loadMoreEncounters')->assertSee($first['id'])->assertSee($second['id'])->assertSet('nextEncounterPage', null);
        $this->assertSame(['1', '2', '2'], Http::recorded()->map(fn($pair) => (string) $pair[0]['page'])->all());
    }

    public function test_encounter_navigation_requires_a_finished_encounter_and_an_eligible_patient(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $page = new EncounterPackageEdit();
        $page->encounterId = 42;
        $page->personId = $person->id;
        $page->encounterUuid = (string) Str::uuid();
        $page->isFinished = false;
        $this->assertNull($page->createCompositionFromEncounterUrl());
        $page->isFinished = true;
        $this->assertSame(route('persons.compositions.temp-disability.create', [$legalEntity, $person, 'encounter' => 42]), $page->createCompositionFromEncounterUrl());

        $page->personId = null;
        $page->prepersonId = $preperson->id;
        $this->assertSame(route('prepersons.compositions.newborn.create', [$legalEntity, $preperson, 'encounter' => 42]), $page->createCompositionFromEncounterUrl());
        $preperson->update(['status' => PrepersonStatus::INACTIVE]);
        $page = new EncounterPackageEdit();
        $page->prepersonId = $preperson->id;
        $page->encounterId = 42;
        $page->encounterUuid = (string) Str::uuid();
        $page->isFinished = true;
        $this->assertNull($page->createCompositionFromEncounterUrl());
    }

    public function test_encounter_deep_link_checks_the_episode_organization_and_local_patient(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $localId = Repository::encounter()->store($encounter + ['diagnoses' => []], $person);
        $episode = $this->episodeForEncounter($encounter, $legalEntity->uuid);
        $outside = $this->episodeForEncounter($encounter, (string) Str::uuid());
        $this->fakeEHealth([
            "*/$person->uuid/encounters/{$encounter['id']}" => Http::response($this->eHealthBody($encounter)),
            "*/$person->uuid/episodes/{$episode['id']}" => Http::sequence()->push($this->eHealthBody($episode))->push($this->eHealthBody($outside)),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            '*/encounters?*' => Http::response($this->eHealthBody([])),
        ]);

        Livewire::withQueryParams(['encounter' => $localId])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->assertSet('form.encounterUuid', $encounter['id'])->assertSet('hasAuthenticationChoice', false);
        Http::assertNotSent(fn($request) => str_contains($request->url(), '/encounters?'));
        Livewire::withQueryParams(['encounter' => $encounter['id']])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->assertSet('selectedEncounter', null);
        $preperson = $this->compositionPreperson();
        Livewire::withQueryParams(['encounter' => $localId])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'preperson'))
            ->assertSet('selectedEncounter', null);
        Http::assertNotSent(fn($request) => str_contains($request->url(), "/$preperson->uuid/encounters/"));
    }

    public function test_second_submission_cannot_send_while_the_first_is_waiting_for_a_job_id(): void
    {
        ['employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $operations = Repository::composition();
        $data = $this->draftData($person, $employee->uuid, (string) Str::uuid(), (string) Str::uuid());
        $snapshot = new SubmissionSnapshot([], []);
        $this->fakeEHealth(['*/composition' => Http::response(['id' => 'first-job', 'status' => 'PENDING'])]);
        $level = DB::transactionLevel();

        $result = $operations->beginCreation($data, $person, auth()->user(), legalEntity()->id, $snapshot);
        $this->assertSame($level, DB::transactionLevel());
        $draft = Composition::forPatient($person)->sole();
        $this->assertSame('DRAFT', $draft->status->value);
        $this->assertNull($draft->uuid);
        $this->assertNull($draft->ehealthLinks()->sole()->href);
        try {
            $operations->beginCreation($data, $person, auth()->user(), legalEntity()->id, $snapshot);
            $this->fail('A second submission was allowed');
        } catch (CompositionGuardException $exception) {
            $this->assertSame(__('compositions.errors.submission_unconfirmed'), $exception->getMessage());
        }

        ProcessComposition::track($result, EHealth::composition()->create([])->validate());

        $this->assertSame('first-job', $result->remoteJobId);
        $this->assertSame(1, CompositionLink::forPatient($person)->count());
    }

    public static function uncertainSubmissions(): array
    {
        return [
            'invalid success response' => [200],
            'timeout' => [408],
            'gateway failure' => [502],
        ];
    }

    #[DataProvider('uncertainSubmissions')]
    public function test_uncertain_creation_remains_reserved_without_dispatching_a_poll(int $status): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            '*/composition' => Http::response(['status' => 'PENDING'], $status),
        ]);

        $source = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')->call('create');
        $this->followCompositionRedirect($source)->assertSet('asyncJobId', null)->assertSee(__('compositions.errors.submission_unconfirmed'))
            ->assertDontSeeHtml('wire:click="create"');
        $source->call('create')->assertNotFound();
        $this->assertNull(CompositionLink::forPatient($person)->pending()->sole()->remoteJobId);
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'POST'));
        Bus::assertNothingBatched();
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->assertSee(__('compositions.errors.submission_unconfirmed'))->assertSet('hasPendingAsyncJobs', false);
    }

    public function test_only_the_submitter_can_recover_a_single_matching_draft_without_resending(): void
    {
        $this->travelTo('2026-09-05 12:00:00');
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person, 'user' => $submitter] = $this->compositionFixture([
            'composition:create', 'composition:search', 'composition:read', 'composition:sign',
        ]);
        $draft = $this->previous($person->uuid, $employee->uuid);
        $draft['status'] = 'PRELIMINARY';
        $draft['section'] = ['focus' => ['value' => $person->uuid]];
        $draft['date'] = now()->addMinute()->toIso8601String();
        $draft['extension'] = [];
        $encounter = $draft['encounter']['value'];
        $id = $draft['identifier']['value'];
        $candidate = ['identifier' => ['value' => $id], 'status' => 'PRELIMINARY'];
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            '*/composition' => Http::response([], 502),
            '*searchComposition*' => Http::sequence()->push([$candidate, ['identifier' => ['value' => (string) Str::uuid()], 'status' => 'FINAL']])
                ->whenEmpty(Http::response([$candidate])),
            "*/composition/$id/episode/*" => Http::sequence()
                ->push(array_replace($draft, ['date' => now()->subDay()->toIso8601String()]))
                ->push(array_replace($draft, ['section' => ['focus' => ['value' => (string) Str::uuid()]]]))
                ->push(array_replace($draft, ['extension' => [['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => true]]]))
                ->push(array_replace_recursive($draft, ['event' => [['period' => ['end' => '2026-09-06T20:59:59Z']]]]))
                ->push(array_replace($draft, ['extension' => [['valueCode' => 'TREATMENT_VIOLATION_DATE', 'valueDate' => '2026-09-03']]]))
                ->push($draft + ['relatesTo' => [['code' => 'replaces', 'targetIdentifier' => ['value' => (string) Str::uuid()]]]])
                ->push($draft + ['relatesTo' => [['code' => 'appends', 'targetIdentifier' => ['value' => (string) Str::uuid()]]]]),
        ]);
        $params = compact('legalEntity', 'person');
        $wizard = Livewire::test(CompositionCreateTempDisability::class, $params)
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')
            ->set('form.eventPeriodStart', '01.09.2026')->set('form.eventPeriodEnd', '05.09.2026')
            ->set('form.treatmentViolation', 'reject_hospitalization')->set('form.treatmentViolationDate', '03.09.2026')
            ->set('form.treatmentViolation', '')->call('create')->assertHasNoErrors();
        $operation = CompositionLink::forPatient($person)->pending()->sole();
        $reader = User::factory()->create();
        $reader->givePermissionToParent('composition:read', 'composition:search');
        $this->actingAs($reader);
        Livewire::test(PatientCompositions::class, $params)->assertDontSee(__('compositions.async.retry_read'))
            ->call('recoverSubmission', $operation->id)->assertNotFound();
        $this->actingAs($submitter);
        Livewire::test(PatientCompositions::class, ['legalEntity' => $legalEntity, 'preperson' => $this->compositionPreperson()])
            ->call('recoverSubmission', $operation->id)->assertNotFound();
        $list = Livewire::test(PatientCompositions::class, $params)->assertSee(__('compositions.async.retry_read'));
        foreach (['ambiguous', 'old', 'wrong focus', 'different accident flag', 'different end date', 'stale violation date', 'different relation'] as $case) {
            $list->call('recoverSubmission', $operation->id)->assertSee(__('compositions.async.result_unavailable'));
            $this->assertSame('PENDING', $operation->fresh()->resultStatus, $case);
            $this->assertNull(Repository::composition()->findForPatientByUuid($person, $id));
        }
        $view = $this->followCompositionRedirect($wizard)->assertSee(__('compositions.async.retry_read'));
        $wizard->call('create')->assertNotFound();
        $view->call('recoverSubmission')->assertSet('compositionUuid', $id)->assertDontSee(__('compositions.async.retry_read'));
        $list->call('$refresh')
            ->assertSee("?draft=$id")->assertDontSee(__('compositions.async.retry_read'));
        $this->assertSame('DONE', $operation->fresh()->resultStatus);
        $this->assertSame($id, $operation->fresh()->composition->uuid);
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'POST'));
        Bus::assertNothingBatched();
    }

    public function test_birth_recovery_checks_the_birth_details_and_open_ended_utc_period(): void
    {
        $method = (string) Str::uuid();
        $snapshot = new SubmissionSnapshot([
            'informWithUuid' => $method,
            'category' => 'LIVE_BIRTH', 'newbornBirthDate' => '01.09.2026', 'newbornSex' => 'FEMALE',
        ], []);
        $document = [
            'identifier' => ['value' => (string) Str::uuid()], 'status' => 'PRELIMINARY',
            'category' => ['coding' => [['code' => 'LIVE_BIRTH']]],
            'extension' => [
                ['valueCode' => 'NEWBORN_BIRTH_DATE', 'valueDate' => '2026-09-01'],
                ['valueCode' => 'NEWBORN_SEX', 'valueString' => 'FEMALE'],
                ['valueCode' => 'AUTHORIZE_WITH', 'valueUuid' => $method],
            ],
            'event' => [['period' => ['start' => '2026-08-31T22:00:01-02:00', 'end' => null]]],
        ];
        $data = objectMapper()->map(new CompositionDetails($document), CompositionData::class);
        $repository = Repository::composition();
        $this->assertTrue($repository->matchesClinicalFields($snapshot, $data));
        foreach ([
            ['extension' => [['valueDate' => '2026-08-31']]],
            ['extension' => [1 => ['valueString' => 'MALE']]],
            ['extension' => [2 => ['valueUuid' => (string) Str::uuid()]]],
            ['event' => [['period' => ['start' => '2026-09-02T00:00:01Z']]]],
            ['event' => [['period' => ['end' => '2026-09-01T20:59:59Z']]]],
        ] as $change) {
            $other = new CompositionDetails(array_replace_recursive($document, $change));
            $this->assertFalse($repository->matchesClinicalFields($snapshot, objectMapper()->map($other, CompositionData::class)));
        }
    }

    public function test_erln_recovery_waits_for_a_fresh_registry_result_and_never_replays_the_patch(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture([
            'composition:search', 'composition:read', 'composition:create',
        ]);
        $final = $this->previous($person->uuid, (string) Str::uuid());
        $final['section']['focus'] = ['value' => $person->uuid];
        $record = $this->storeDocument($final, $person, (string) Str::uuid());
        $item = ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD'];
        $old = $item + ['integrationStatus' => 'ERROR', 'statusMessage' => 'Registry error', 'updatedAt' => now()->subHour()->toIso8601String()];
        $this->storeIntegrations($record, [$old]);
        $this->fakeEHealth([
            '*/erln' => Http::response([], 502),
            '*/integrationData' => Http::sequence()->push([$old])->push([$old])->push([$item + [
                'integrationStatus' => 'DONE', 'updatedAt' => now()->utc()->addMinute()->toDateTimeString(), 'details' => ['SL_NUM' => 'ELN-123'],
            ]]),
            "*/composition/$record->uuid/episode/*" => Http::response($final),
        ]);
        $list = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('openErlnResendModal', $record->uuid)->call('resendErln')->assertSee(__('compositions.async.retry_read'));
        $operation = $record->ehealthLinks()->pending()->sole();
        $list->call('recoverSubmission', $operation->id)->assertSee(__('compositions.async.result_unavailable'))
            ->call('openErlnResendModal', $record->uuid)->call('resendErln');
        $this->assertSame('PENDING', $operation->fresh()->resultStatus);
        $list->call('recoverSubmission', $operation->id)->assertSee('ELN-123')->assertDontSee(__('compositions.async.retry_read'));
        $this->assertSame('DONE', $operation->fresh()->resultStatus);
        $this->assertSame('DONE', $record->fresh()->erln->integrationStatus);
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'PATCH'));
        Bus::assertNothingBatched();
    }

    public function test_a_done_retry_waits_for_a_new_erln_result_before_releasing_the_reservation(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $final = $this->previous($person->uuid, (string) Str::uuid());
        $final['section']['focus'] = ['value' => $person->uuid];
        $record = $this->storeDocument($final, $person, (string) Str::uuid());
        $error = ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'ERROR', 'statusMessage' => 'Registry error'];
        $old = $error + ['updatedAt' => now()->subHour()->toIso8601String()];
        $this->storeIntegrations($record, [$old]);
        $this->fakeEHealth([
            '*/erln' => Http::response(['id' => 'retry', 'status' => 'PENDING']),
            '*/composition/job/retry' => Http::response(['status' => 'DONE']),
            "*/composition/$record->uuid/episode/*/integrationData" => Http::sequence()
                ->push([$old])->push([$old])->push([$error])->push([$error + ['updatedAt' => now()->addMinute()->toIso8601String()]]),
            "*/composition/$record->uuid/episode/*" => Http::response($final),
        ]);
        $list = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('openErlnResendModal', $record->uuid)->call('resendErln');
        Event::fake([EHealthSubmissionUpdated::class]);
        $this->runWorker('retry')->assertReleased();
        $list->call('openErlnResendModal', $record->uuid)->call('resendErln');
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'PATCH'));
        $this->runWorker('retry')->assertReleased();
        $this->assertSame('PENDING', $record->fresh()->latestSubmission->resultStatus);
        Event::assertNotDispatched(EHealthSubmissionUpdated::class);
        $this->runWorker('retry')->assertNotReleased();
        $this->assertSame('DONE', $record->fresh()->latestSubmission->resultStatus);
        Event::assertDispatched(EHealthSubmissionUpdated::class, fn($event) => $event->submissionId === $record->fresh()->latestSubmission->id
            && $event->broadcastOn()->name === 'private-App.Models.User.' . auth()->id());
    }

    public function test_confirmed_rejection_allows_a_corrected_creation(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            '*/composition' => Http::sequence()->push(['error' => ['message' => 'Invalid data']], 422)
                ->push(['id' => 'corrected', 'status' => 'PENDING']),
        ]);

        $wizard = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')->call('create')->assertSet('asyncJobId', null);
        $this->assertFalse(CompositionLink::forPatient($person)->pending()->exists());
        $draft = Composition::forPatient($person)->sole();
        $this->assertTrue($draft->isEditable);
        $this->followCompositionRedirect($wizard->call('create'))->assertSet('asyncJobId', 'corrected');
        $this->assertSame($draft->id, Composition::forPatient($person)->sole()->id);
        $this->assertSame(2, $draft->ehealthLinks()->count());
    }

    public function test_accepted_creation_stays_reserved_if_the_job_id_cannot_be_attached(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $first = (string) Str::uuid();
        $second = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([
                $this->compositionEncounter($first, $employee->uuid), $this->compositionEncounter($second, $employee->uuid),
            ]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            '*/composition' => Http::response(['id' => 'reused-job-id', 'status' => 'PENDING']),
        ]);

        $params = compact('legalEntity', 'person');
        $start = fn(string $encounter) => Livewire::test(CompositionCreateTempDisability::class, $params)
            ->call('selectEncounter', $encounter)->call('skipAuthMethod');
        $this->followCompositionRedirect($start($first)->call('create'))->assertSet('asyncJobId', 'reused-job-id');
        $secondTab = $start($second)->call('create');
        $this->followCompositionRedirect($secondTab)->assertSet('asyncJobId', null)->assertSee(__('clinical-storage.remote_import_pending'));
        $secondTab->call('create')->assertNotFound();
        $this->assertCount(2, Http::recorded(fn($request) => $request->method() === 'POST'));
        $this->assertNull(CompositionLink::forPatient($person)->pending()->whereRelation('job', 'request_data->context->encounter', $second)->sole()->remoteJobId);
    }

    public static function pollingFailures(): array
    {
        return ['queue unavailable' => [true], 'worker retries exhausted' => [false]];
    }

    #[DataProvider('pollingFailures')]
    public function test_sync_resumes_stopped_polling_without_resending_the_creation(bool $dispatchFailed): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $draft = $this->previous($person->uuid, $employee->uuid);
        $draft['status'] = 'PRELIMINARY';
        $encounter = $draft['encounter']['value'];
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            '*/composition' => Http::response(['id' => 'stopped-job', 'status' => 'PENDING']),
            '*/composition/job/stopped-job' => Http::response([
                'status' => 'DONE', 'links' => [['href' => '/api/patients/composition/' . $draft['identifier']['value']]],
            ]),
            "*/encounter/$encounter" => Http::response($draft),
            '*searchComposition*' => Http::response([]),
        ]);
        $bus = Bus::getFacadeRoot();
        if ($dispatchFailed) {
            Bus::partialMock()->shouldReceive('batch')->once()->andThrow(new RuntimeException('Queue unavailable'));
        }
        $wizard = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')->call('create');
        $wizard = $this->followCompositionRedirect($wizard)->assertSet('asyncJobId', 'stopped-job')->assertDontSeeHtml('wire:click="save"');
        if ($dispatchFailed) {
            Bus::swap($bus);
            $wizard->assertSee(__('compositions.errors.polling_suspended'))->assertDontSeeHtml('wire:poll');
        } else {
            Notification::fake();
            $batch = Bus::batched(fn($batch) => $batch->jobs->first() instanceof ProcessComposition)->sole();
            $worker = $batch->jobs->first()->withFakeQueueInteractions();
            $worker->withFakeBatch(options: $batch->options);
            $worker->failed(new RuntimeException('Worker retries exhausted'));
        }
        $wizard->dispatch('composition-submission-updated')->assertSee(__('compositions.errors.polling_suspended'))->assertSet('canRecover', true);
        $stale = Livewire::withQueryParams(['job' => 'stopped-job'])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))->assertSet('canRecover', true);

        Bus::fake();
        $registry = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->assertSee(__('compositions.errors.polling_suspended'))->assertSet('hasPendingAsyncJobs', false);
        if ($dispatchFailed) {
            $wizard->call('recoverSubmission')->assertOk()->assertSet('asyncJobErrors', [])->assertSet('asyncJobStatus', 'PENDING');
        }
        $registry->call('sync')->assertSeeHtml('wire:click="$refresh"')->call('sync');
        Bus::assertBatchCount(1);
        Bus::assertBatched(fn($batch) => $batch->jobs->first()->operation->remoteJobId === 'stopped-job');
        if (!$dispatchFailed) {
            $wizard->dispatch('composition-submission-updated')->assertSet('asyncJobStatus', 'PENDING')->assertSet('asyncJobErrors', []);
        }
        $this->runWorker('stopped-job')->assertNotReleased();
        $stale->call('recoverSubmission')->assertOk()->assertSet('asyncJobStatus', 'DONE')->assertSet('canRecover', false);
        Bus::assertBatchCount(1);
        $wizard->dispatch('composition-submission-updated')->assertSeeHtml('wire:click="loadPrintForm"')
            ->assertDontSee(__('compositions.errors.polling_suspended'))->assertSet('asyncJobErrors', []);
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'POST'));
    }

    public function test_sync_recovers_legacy_jobs_by_author_or_batch_but_never_overrides_current_ownership(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person, 'user' => $user] = $this->compositionFixture();
        $this->fakeEHealth(['*searchComposition*' => Http::response([])]);
        $jobs = [
            'legacy' => [],
            'foreign-user' => ['userId' => $user->id + 1, 'legalEntityId' => $legalEntity->id],
            'foreign-entity' => ['userId' => $user->id, 'legalEntityId' => $legalEntity->id + 1],
            'incomplete' => ['userId' => $user->id],
            'not-author' => [],
        ];
        foreach ($jobs as $id => $request) {
            $author = $id === 'not-author' ? (string) Str::uuid() : $employee->uuid;
            $operation = $this->pendingOperation($id, CompositionAction::CREATE, $person, $author, (string) Str::uuid(), (string) Str::uuid(), request: $request);
            Repository::composition()->suspendSubmission($operation);
        }
        $retry = $this->pendingOperation('legacy-retry', CompositionAction::ERLN_RETRY, $person, (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid());
        $this->compositionJob('legacy-retry')->failed(new RuntimeException('Worker stopped'));
        $this->assertSame($user->id, $retry->fresh()->job->request_data['userId']);
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))->call('sync')->call('sync');
        Bus::assertBatchCount(2);
        foreach (['legacy', 'legacy-retry'] as $id) {
            Bus::assertBatched(fn($batch) => $batch->jobs->first()->operation->remoteJobId === $id);
        }
        Http::assertSentCount(2);
    }

    public function test_legacy_birth_snapshot_reopens_only_for_the_linked_pair_and_job_details_stay_local(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $mother] = $this->compositionFixture();
        $baby = $this->compositionPreperson();
        $encounter = (string) Str::uuid();
        $episode = (string) Str::uuid();
        $operation = $this->pendingOperation(
            'old-birth',
            CompositionAction::CREATE,
            $baby,
            $employee->uuid,
            $encounter,
            $episode,
            type: CompositionType::NEWBORN,
            request: [
                'form' => ['type' => 'NEWBORN', 'category' => 'LIVE_BIRTH', 'personUuid' => $mother->uuid, 'prepersonUuid' => $baby->uuid],
                'selectedEncounter' => ['authorName' => 'Original doctor'],
            ],
        );
        $this->fakeEHealth([]);
        Livewire::withQueryParams(['job' => 'old-birth', 'draft' => (string) Str::uuid()])
            ->test(CompositionCreateNewborn::class, ['legalEntity' => $legalEntity, 'person' => $mother])
            ->assertNotFound();
        $open = fn(array $card) => Livewire::withQueryParams(['job' => 'old-birth'])->test(CompositionCreateNewborn::class, $card + ['legalEntity' => $legalEntity]);
        foreach (['preperson' => $baby, 'person' => $mother] as $key => $patient) {
            $open([$key => $patient])->assertSet('selectedEncounter.episodeUuid', $episode)->assertSee('Original doctor')
                ->assertSee($encounter)->assertSeeLivewire(SubmissionStatus::class);
        }
        $open(['preperson' => $this->compositionPreperson()])->assertNotFound();
        $other = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '2000-01-01', 'gender' => 'FEMALE']);
        $open(['person' => $other])->assertNotFound();
        $params = [
            'recordType' => Composition::class, 'recordId' => $operation->linkableId,
            'recordStatusLabel' => 'PENDING', 'submissionId' => $operation->id,
        ];
        $status = Livewire::test(SubmissionStatus::class, $params);
        $operation->job->update(['status' => 'FAILED', 'response_data' => ['errors' => ['Invalid date']]]);
        $status->call('checkStatus')->assertSet('statusLabel', __('compositions.async.status.failed'))
            ->assertDispatched('composition-submission-updated')->assertSet('showDetails', false);
        $status->call('openDetails')->assertSet('showDetails', true)->assertSee('old-birth')->assertSee('Invalid date')
            ->assertSee(__('compositions.async.status.failed'))->assertDispatched('composition-submission-updated');
        $operation->job->update(['request_data' => $operation->job->request_data + ['userId' => auth()->id(), 'legalEntityId' => $legalEntity->id + 1]]);
        $open(['person' => $mother])->assertNotFound();
        Livewire::test(SubmissionStatus::class, $params)->assertForbidden();
        $operation->job->update(['request_data' => array_replace($operation->job->request_data, ['legalEntityId' => $legalEntity->id])]);
        $this->actingAs(User::factory()->create());
        $status->call('openDetails')->assertForbidden();
        Http::assertNothingSent();
        Bus::assertNothingBatched();
    }

    public function test_signing_a_changed_period_requires_a_new_review_even_if_another_tab_synced_it(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture([
            'composition:create', 'composition:read', 'composition:search', 'composition:sign',
        ]);
        $document = $this->previous($person->uuid, $employee->uuid);
        $document['status'] = 'PRELIMINARY';
        $record = $this->storeDocument($document, $person, (string) Str::uuid());
        $params = compact('legalEntity', 'person');
        $open = fn() => Livewire::withQueryParams(['draft' => $record->uuid])
            ->test(CompositionCreateTempDisability::class, $params)
            ->assertSee('05.09.2026')->call('openSigningModal')->set('form.knedp', 'ca-1');
        $first = $open();
        $second = $open();
        $document['event'][0]['period']['end'] = '2026-09-25T20:59:59Z';
        $this->fakeEHealth([
            "*/composition/$record->uuid/episode/*" => Http::response($document),
            '*/sign' => Http::response(['id' => 'sign-reviewed', 'status' => 'PENDING']),
        ]);
        foreach ([$first, $second] as $wizard) {
            $wizard->call('sign', base64_encode('test'), 'test')->assertSet('showSignatureModal', false)
                ->assertSee(__('compositions.errors.review_changed'))->assertSee('25.09.2026');
        }
        app(SignatureProvider::class)->shouldNotHaveReceived('signData');
        Http::assertNotSent(fn($request) => $request->method() === 'PATCH');
        $this->assertFalse($record->ehealthLinks()->exists());
        $first->call('openSigningModal')->call('sign', base64_encode('test'), 'test')->assertRedirect();
        app(SignatureProvider::class)->shouldHaveReceived('signData')->once()->withArgs(static fn($signed) => $signed === $document);
    }

    public function test_a_change_during_signing_closes_the_modal_and_does_not_send_the_stale_signature(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture([
            'composition:create', 'composition:read', 'composition:search', 'composition:sign',
        ]);
        $document = $this->previous($person->uuid, $employee->uuid);
        $document['status'] = 'PRELIMINARY';
        $episode = (string) Str::uuid();
        $record = $this->storeDocument($document, $person, $episode);
        $this->fakeEHealth(["*/composition/$record->uuid/episode/*" => Http::response($document)]);
        $signer = $this->mock(SignatureProvider::class);
        $signer->shouldReceive('getCertificateAuthorities')->andReturn([]);
        $signer->shouldReceive('signData')->once()->andReturnUsing(function () use ($document, $person, $episode): string {
            $document['event'][0]['period']['end'] = '2026-09-25T20:59:59Z';
            $this->storeDocument($document, $person, $episode);

            return 'stale-signature';
        });

        Livewire::withQueryParams(['draft' => $record->uuid])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->assertSee('05.09.2026')->call('openSigningModal')->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('test'), 'test')->assertSet('showSignatureModal', false)
            ->assertSee(__('compositions.errors.review_changed'))->assertSee('25.09.2026');

        Http::assertNotSent(fn($request) => $request->method() === 'PATCH');
        $this->assertFalse($record->ehealthLinks()->exists());
    }

    public function test_a_changed_birth_date_requires_a_new_review_when_signing_from_the_mothers_card(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $mother] = $this->compositionFixture([
            'composition:create', 'composition:read', 'composition:search', 'composition:sign',
        ]);
        $baby = $this->compositionPreperson();
        $document = [
            'identifier' => ['value' => (string) Str::uuid()], 'status' => 'PRELIMINARY',
            'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => 'NEWBORN']]],
            'category' => ['coding' => [['code' => 'LIVE_BIRTH']]],
            'author' => ['value' => $employee->uuid], 'encounter' => ['value' => (string) Str::uuid()],
            'subject' => ['value' => $baby->uuid], 'section' => ['focus' => ['value' => $mother->uuid]],
            'extension' => [['valueCode' => 'NEWBORN_BIRTH_DATE', 'valueDate' => '2026-09-02']],
        ];
        $record = $this->storeDocument($document, $baby, (string) Str::uuid());
        $document['extension'][0]['valueDate'] = '2026-09-03';
        $this->fakeEHealth(["*/composition/$record->uuid/episode/*" => Http::response($document)]);
        Livewire::withQueryParams(['draft' => $record->uuid])
            ->test(CompositionCreateNewborn::class, ['legalEntity' => $legalEntity, 'person' => $mother])
            ->assertSee('02.09.2026')->call('openSigningModal')->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('test'), 'test')->assertSet('showSignatureModal', false)
            ->assertSee(__('compositions.errors.review_changed'))->assertSee('03.09.2026');
        app(SignatureProvider::class)->shouldNotHaveReceived('signData');
        $this->assertFalse($record->ehealthLinks()->exists());
    }

    public function test_an_imported_self_focus_may_be_implicit_but_a_caregiver_cannot_be_inferred(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture([
            'composition:create', 'composition:read', 'composition:search', 'composition:sign',
        ]);
        $document = $this->previous($person->uuid, $employee->uuid);
        $document['status'] = 'PRELIMINARY';
        foreach (['CHILD_CARE', 'SICKNESS'] as $category) {
            $document['identifier']['value'] = (string) Str::uuid();
            $document['category']['coding'][0]['code'] = $category;
            $record = $this->storeDocument($document, $person, (string) Str::uuid());
            $this->fakeEHealth([
                "*/composition/$record->uuid/episode/*" => Http::response($document + ['section' => ['focus' => ['value' => $person->uuid]]]),
                '*/sign' => Http::response(['id' => 'sign-self', 'status' => 'PENDING']),
            ]);
            Livewire::withQueryParams(['draft' => $record->uuid])->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
                ->call('openSigningModal')->set('form.knedp', 'ca-1')->call('sign', base64_encode('test'), 'test');
            $this->assertSame($category === 'SICKNESS', $record->pendingSubmissions()->exists());
        }
        app(SignatureProvider::class)->shouldHaveReceived('signData')->once();
    }

    public function test_a_registry_import_cannot_be_signed_before_create_merges_it_into_the_original_draft(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture([
            'composition:create', 'composition:read', 'composition:search', 'composition:sign',
        ]);
        $document = $this->previous($person->uuid, $employee->uuid);
        $document['status'] = 'PRELIMINARY';
        $document['episodeOfCare']['value'] = (string) Str::uuid();
        $id = $document['identifier']['value'];
        $creation = $this->pendingOperation(
            'early-create',
            CompositionAction::CREATE,
            $person,
            $employee->uuid,
            $document['encounter']['value'],
            $document['episodeOfCare']['value'],
        );
        $this->fakeEHealth([
            '*searchComposition*' => Http::response([$document]),
            "*/composition/$id/episode/*" => Http::response($document),
            '*/composition/job/early-create' => Http::response(['status' => 'DONE', 'links' => [['href' => "/composition/$id"]]]),
            '*/sign' => Http::response(['id' => 'after-create', 'status' => 'PENDING']),
        ]);
        $params = compact('legalEntity', 'person');
        Livewire::test(PatientCompositions::class, $params)->call('sync');
        $open = fn() => Livewire::withQueryParams(['draft' => $id])->test(CompositionCreateTempDisability::class, $params);
        $open()->call('openSigningModal')->assertSet('showSignatureModal', false)->assertSee(__('compositions.async.pending'))
            ->set('form.knedp', 'ca-1')->call('sign', base64_encode('test'), 'test');
        app(SignatureProvider::class)->shouldNotHaveReceived('signData');
        Http::assertNotSent(fn($request) => $request->method() === 'PATCH');
        $repository = Repository::composition();
        $imported = $repository->findForPatientByUuid($person, $id);
        try {
            $repository->beginSignature(
                $imported,
                $person,
                auth()->user(),
                legalEntity()->id,
                new SubmissionSnapshot([], []),
            );
            $this->fail('The locked SIGN reservation must also check the other draft.');
        } catch (CompositionGuardException $exception) {
            $this->assertSame(__('compositions.async.pending'), $exception->getMessage());
        }
        $worker = $this->compositionJob('early-create');
        $worker->handle();
        $worker->assertNotReleased();
        $this->assertSame('DONE', $creation->fresh()->resultStatus);
        $this->assertSame($creation->linkableId, Composition::forPatient($person)->sole()->id);
        $open()->call('openSigningModal')->set('form.knedp', 'ca-1')->call('sign', base64_encode('test'), 'test')->assertRedirect();
        $this->assertSame(2, $creation->composition->ehealthLinks()->count());
    }

    public function test_unconfirmed_signature_blocks_resubmission_until_full_import_shows_the_final_document(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture(
            ['composition:create', 'composition:read', 'composition:search', 'composition:sign'],
        );
        $final = $this->previous($person->uuid, $employee->uuid);
        $draft = array_replace($final, ['status' => 'PRELIMINARY']);
        $encounter = $draft['encounter']['value'];
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            '*/composition' => Http::response(['id' => 'draft-job', 'status' => 'PENDING']),
            '*/composition/job/draft-job' => Http::response([
                'status' => 'DONE', 'links' => [['href' => '/api/patients/composition/' . $draft['identifier']['value']]],
            ]),
            "*/encounter/$encounter" => Http::sequence()->push($draft)->push($draft)->push($draft)->push($draft)->push($final),
            '*/sign' => Http::failedConnection(),
            '*searchComposition*' => Http::response([$final]),
        ]);

        $wizard = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')->call('create');
        $wizard = $this->followCompositionRedirect($wizard);
        $this->runWorker('draft-job');
        $wizard->dispatch('composition-submission-updated')->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('test'), 'test');
        $view = $this->followCompositionRedirect($wizard)->assertSee(__('compositions.errors.submission_unconfirmed'))
            ->assertDontSeeHtml('wire:click="openSigningModal"')
            ->call('recoverSubmission')->assertSee(__('compositions.async.result_unavailable'))->assertSet('asyncJobStatus', 'PENDING');
        app(SignatureProvider::class)->shouldHaveReceived('signData')->once();
        $list = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'));
        Event::fake([EHealthSubmissionUpdated::class]);
        $list->call('sync')->assertSee(__('compositions.errors.submission_unconfirmed'));
        Event::assertNotDispatched(EHealthSubmissionUpdated::class);
        $list->call('sync')->assertDontSee(__('compositions.errors.submission_unconfirmed'));
        Event::assertDispatched(EHealthSubmissionUpdated::class, fn($event) => $event->submissionId === $view->get('compositionLinkId'));
        $view->call('recoverSubmission')->assertSet('asyncJobStatus', 'DONE')->assertSeeHtml('wire:click="loadPrintForm"');
        $this->assertSame('DONE', CompositionLink::forPatient($person)->whereRelation('job', 'request_data->action', CompositionAction::SIGN->value)->sole()->resultStatus);
    }

    public function test_failed_job_is_reported_on_the_card_without_resubmitting_the_document(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([['type' => 'NA']])),
            '*/composition' => Http::response(['id' => 'failed-job', 'status' => 'PENDING']),
            '*/composition/job/failed-job' => Http::response(['status' => 'FAILED', 'errors' => [['message' => 'Invalid period']]]),
        ]);
        $wizard = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter)->assertSet('authMethods', [])->call('skipAuthMethod')
            ->call('create');
        $wizard = $this->followCompositionRedirect($wizard)->assertSet('asyncJobId', 'failed-job');
        $this->runWorker('failed-job')->assertNotReleased();
        $draft = Composition::forPatient($person)->sole();
        $edit = route('persons.compositions.edit', [$legalEntity, $person, $draft]);
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->set('filterStatus', 'DRAFT')->call('search')->assertDontSee(__('composition-errors.1039'))->assertSee(__('compositions.async.status.failed'))
            ->assertSee('?job=failed-job')->assertSee($edit)
            ->assertDontSeeHtml('wire:click="loadPrintForm(')->assertDontSee('?draft=');
        Http::assertNotSent(fn($request) => str_contains($request->url(), 'searchComposition'));
        $wizard->dispatch('composition-submission-updated')->assertSet('asyncJobStatus', 'FAILED')->assertDontSee(__('composition-errors.1039'))->assertSee($edit)
            ->assertSeeHtml('href="' . route('persons.compositions.temp-disability.create', [$legalEntity, $person]) . '"');
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'POST'));
    }

    public function test_failed_creation_keeps_its_original_snapshot_after_a_successful_correction(): void
    {
        $this->travelTo('2026-09-05 12:00:00');
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $params = compact('legalEntity', 'person');
        $this->fakeEncounters([$encounter]);
        $wizard = Livewire::test(CompositionCreateTempDisability::class, $params)
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')
            ->set('form.eventPeriodStart', '01.09.2026')->set('form.eventPeriodEnd', '03.09.2026');
        $this->fakeEHealth([
            ...$this->encounterRoutes([$encounter]),
            '*/composition' => Http::response(['id' => 'rejected', 'status' => 'PENDING']),
            '*/composition/job/rejected' => Http::response(['status' => 'FAILED', 'errors' => [['message' => 'Invalid period']]]),
        ]);
        $wizard->call('create')->assertHasNoErrors();
        $this->runWorker('rejected')->assertNotReleased();
        $draft = Composition::forPatient($person)->sole();
        $failed = $draft->latestSubmission;
        $this->fakeEncounters([$encounter]);
        $editor = Livewire::test(CompositionCreateTempDisability::class, $params + ['composition' => $draft])
            ->assertDontSeeHtml('wire:click="delete"')
            ->assertSet('form.eventPeriodEnd', '03.09.2026')->set('form.category', 'QUARANTINE')->set('form.eventPeriodEnd', '05.09.2026');
        $this->followCompositionRedirect($editor->call('save')->assertHasNoErrors())
            ->assertSee('05.09.2026')->assertDontSee('03.09.2026')->assertDontSee(__('composition-errors.1039'));
        $this->fakeEncounters([$encounter]);
        $editor = Livewire::test(CompositionCreateTempDisability::class, $params + ['composition' => $draft->refresh()]);
        $document = $this->previous($person->uuid, $employee->uuid);
        $document['status'] = 'PRELIMINARY';
        $document['encounter']['value'] = $encounter['id'];
        $document['category']['coding'][0]['code'] = 'QUARANTINE';
        $document['extension'] = [];
        $uuid = $document['identifier']['value'];
        $this->fakeEHealth([
            ...$this->encounterRoutes([$encounter]),
            '*/composition' => Http::response(['id' => 'corrected', 'status' => 'PENDING']),
            '*/composition/job/corrected' => Http::response(['status' => 'DONE', 'links' => [['href' => "/api/patients/composition/$uuid"]]]),
            "*/encounter/{$encounter['id']}" => Http::response($document),
        ]);
        $editor->call('create')->assertHasNoErrors();
        $this->runWorker('corrected')->assertNotReleased();
        $this->assertSame($uuid, $draft->refresh()->uuid);
        $this->assertSame('QUARANTINE', $draft->category->value);
        $this->assertSame(2, $draft->ehealthLinks()->count());
        Livewire::withQueryParams(['job' => 'rejected'])->test(CompositionCreateTempDisability::class, $params)
            ->assertSet('form.category', 'SICKNESS')
            ->assertSet('form.eventPeriodEnd', '03.09.2026')->assertSee('03.09.2026')->assertDontSee(__('composition-errors.1039'))
            ->assertSeeHtml('wire:click="openDetails"')
            ->assertDontSeeHtml('wire:click="create"')->assertDontSeeHtml('wire:model="form.eventPeriodEnd"')
            ->assertDontSee($uuid)->assertDontSee(__('compositions.actions.edit_draft'));
        Livewire::test(SubmissionStatus::class, [
            'recordType' => Composition::class, 'recordId' => $draft->id, 'submissionId' => $failed->id, 'recordStatusLabel' => 'FAILED',
        ])->call('checkStatus')->assertSet('jobId', 'rejected')->assertSet('statusLabel', __('compositions.async.status.failed'))
            ->assertDontSee(__('composition-errors.1039'))->call('openDetails')->assertSet('showDetails', true)
            ->assertSet('job.created', [])->assertSee(__('composition-errors.1039'));
    }

    public function test_disability_requires_acknowledgment_and_blocks_another_request_while_pending(): void
    {
        $this->travelTo('2026-09-05 12:00:00');
        ['legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*/composition' => Http::response(['data' => ['id' => 'disability-job', 'status' => 'PENDING']]),
        ]);
        $params = compact('legalEntity', 'preperson');
        $start = fn() => Livewire::test(CompositionCreateTempDisability::class, $params)
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')
            ->set('form.eventPeriodStart', '01.09.2026')->set('form.eventPeriodEnd', '05.09.2026');

        $source = $start()->call('create')->assertHasErrors(['form.acknowledgedUnidentifiedErln'])
            ->call('acknowledgeUnidentifiedErln')->call('create')
            ->assertHasNoErrors();
        $this->followCompositionRedirect($source)->assertSet('asyncJobId', 'disability-job');
        $start()->call('acknowledgeUnidentifiedErln')->call('create')->assertSet('asyncJobId', null);

        $posts = Http::recorded(static fn($request) => $request->method() === 'POST');
        $this->assertCount(1, $posts);
        $body = $posts->first()[0]->data();
        $this->assertSame('TEMP_DISABILITY', data_get($body, 'type.coding.0.code'));
        $this->assertSame('2026-09-05T20:59:59Z', data_get($body, 'event.0.period.end'));
        $draft = Composition::forPatient($preperson)->sole();
        $this->assertSame($encounter, $draft->encounterUuid);
        $this->assertSame($legalEntity->uuid, $draft->custodian->value);
        $this->assertSame('05.09.2026', $draft->eventPeriodEndDate);
        $this->assertSame('SICKNESS', $draft->category->value);
        $this->assertNull($draft->syncedAt);
        $this->assertSame([], $body['extension']);
        $this->assertArrayNotHasKey('relatesTo', $body);
    }

    public function test_caregiver_search_and_selection_require_patient_search_permission(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $caregiver] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $encounter = (string) Str::uuid();
        $this->fakeEncounters([$this->compositionEncounter($encounter, $employee->uuid)]);

        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'preperson'))
            ->call('selectEncounter', $encounter)->set('form.category', 'CHILD_CARE')
            ->set('counterpartQuery', $caregiver->uuid)->call('searchCounterpart')
            ->assertSee(__('patients.policy.view_any'))->assertDontSee($caregiver->fullName)
            ->call('selectCaregiver', $caregiver->id)->assertOk()->assertSee(__('patients.policy.view_any'))
            ->assertSet('form.sectionFocusUuid', '')->assertSet('caregiverFullName', '')
            ->assertSet('form.encounterUuid', $encounter)->assertSet('counterpartQuery', $caregiver->uuid);
        Http::assertNotSent(fn($request) => str_contains($request->url(), 'authentication_methods'));
    }

    public function test_care_conclusion_uses_the_identified_caregivers_authentication_and_the_childs_encounter(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $caregiver] = $this->compositionFixture(['composition:create', 'person:read']);
        $preperson = $this->compositionPreperson();
        $other = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'FEMALE']);
        $method = (string) Str::uuid();
        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            "*/$caregiver->uuid/authentication_methods*" => Http::response($this->eHealthBody([['id' => $method, 'type' => 'OTP']])),
            "*/$other->uuid/authentication_methods*" => Http::response($this->eHealthBody([])),
            '*/composition' => Http::response(['data' => ['id' => 'care-job', 'status' => 'PENDING']]),
        ]);

        $source = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'preperson'))
            ->call('selectEncounter', $encounter)->set('form.category', 'CHILD_CARE')
            ->call('create')->assertHasErrors(['form.sectionFocusUuid'])
            ->set('counterpartQuery', 'Якийсь')->call('searchCounterpart')->assertSee($caregiver->fullName)
            ->call('selectCaregiver', $caregiver->id)->call('selectAuthMethod', $method)
            ->assertSet('isReadyToSave', true)->call('selectCaregiver', $other->id)
            ->assertSet('form.sectionFocusUuid', $other->uuid)->assertSet('form.informWithUuid', null)
            ->assertSet('isReadyToSave', false)->assertSet('authMethods', [])
            ->set('form.category', 'SICKNESS')->assertSet('form.informWithUuid', null)
            ->assertSet('form.sectionFocusUuid', $preperson->uuid)->assertSet('authMethods', [])
            ->set('form.category', 'CHILD_CARE')->call('selectCaregiver', $caregiver->id)
            ->call('selectAuthMethod', $method)->call('create')->assertHasNoErrors();
        $this->followCompositionRedirect($source)->assertSet('asyncJobId', 'care-job');

        Http::assertSent(static fn($request) => $request->method() === 'POST'
            && data_get($request->data(), 'section.focus.type.coding.0.code') === 'person'
            && data_get($request->data(), 'section.focus.value') === $caregiver->uuid
            && data_get($request->data(), 'subject.value') === $preperson->uuid
            && data_get($request->data(), 'encounter.value') === $encounter
            && data_get($request->data(), 'extension.0.valueUuid') === $method);
    }

    public function test_worker_results_advance_the_wizard_and_signing_uses_the_complete_fresh_document(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture(
            scopes: ['composition:create', 'composition:read', 'composition:search', 'composition:sign', 'patient_summary:read'],
            guard: 'ehealth',
        );
        $this->fakeSignatureService('signed-document');
        $draft = $this->previous($person->uuid, $employee->uuid);
        $draft['status'] = 'PRELIMINARY';
        $encounter = $draft['encounter']['value'];
        $fresh = $draft + ['title' => 'Fresh draft', 'extraField' => ['preserve' => true]];
        $final = array_replace($fresh, ['status' => 'FINAL', 'title' => 'Signed']);
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            '*/composition' => Http::response(['data' => ['id' => 'draft-job', 'status' => 'PENDING']]),
            '*/composition/job/draft-job' => Http::sequence()->push(['status' => 'PENDING'])->push(['data' => [
                'status' => 'DONE', 'links' => [['href' => '/api/patients/composition/' . $draft['identifier']['value']]],
            ]]),
            '*/composition/job/sign-job' => Http::response(['data' => ['status' => 'DONE']]),
            '*/sign' => Http::response(['data' => ['id' => 'sign-job', 'status' => 'PENDING']]),
            '*integrationData*' => Http::response([]),
            "*/encounter/$encounter" => Http::sequence()->push(['data' => $draft])->push(['data' => $final])
                ->push(['data' => $fresh])->push(['data' => $final]),
        ]);

        $wizard = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter)->assertSet('form.encounterUuid', $encounter)
            ->call('skipAuthMethod')->call('create')->assertHasNoErrors();
        $wizard = $this->followCompositionRedirect($wizard)->assertSet('asyncJobId', 'draft-job')->assertSet('compositionUuid', null);
        Event::fake([EHealthSubmissionUpdated::class]);
        $wizard->dispatch('composition-submission-updated')->assertSet('asyncJobStatus', 'PENDING');
        Http::assertNotSent(fn($request) => str_contains($request->url(), '/composition/job/'));
        $this->runWorker('draft-job')->assertReleased();
        Event::assertNotDispatched(EHealthSubmissionUpdated::class);
        $this->runWorker('draft-job')->assertNotReleased();
        Event::assertDispatched(EHealthSubmissionUpdated::class, fn($event) => $event->submissionId === $wizard->get('compositionLinkId'));
        $wizard->dispatch('composition-submission-updated')->assertSee(__('compositions.status.preliminary'))
            ->call('openSigningModal')->call('sign')->assertSet('showSignatureModal', true)
            ->assertHasErrors(['form.knedp', 'form.password', 'form.keyContainer'])
            ->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('test'), 'test')->assertSee(__('compositions.errors.status_changed'))
            ->assertSet('asyncJobId', 'draft-job');
        app(SignatureProvider::class)->shouldNotHaveReceived('signData');
        $composition = Composition::findOrFail($wizard->get('compositionId'));
        Livewire::test(CompositionView::class, compact('legalEntity', 'person', 'composition'))
            ->assertDontSeeHtml('wire:click="openSigningModal"')->assertSee('?draft=' . $composition->uuid);
        $this->assertFalse(method_exists(CompositionView::class, 'sign'));
        $this->get(route('persons.compositions.edit', [$legalEntity, $person, $composition]))->assertNotFound();
        $otherTab = Livewire::withQueryParams(['draft' => $composition->uuid])->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('openSigningModal')->assertSet('showSignatureModal', true);
        $wizard = $this->followCompositionRedirect($wizard->call('sign', base64_encode('test'), 'test')->assertHasNoErrors())
            ->assertSet('asyncJobId', 'sign-job')
            ->assertSet('asyncJobStatus', 'PENDING')->assertDontSeeHtml('wire:click="openSigningModal"');
        $otherTab->call('sign')->assertSet('showSignatureModal', false)->assertSet('isReviewable', false)
            ->assertDontSeeHtml('wire:click="loadPrintForm"');
        app(SignatureProvider::class)->shouldHaveReceived('signData')->once()->withArgs(static fn($document) => $document === $fresh);
        Http::assertSent(static fn($request) => str_ends_with($request->url(), '/sign') && $request->data() === ['data' => 'signed-document']);
        $this->runWorker('sign-job')->assertNotReleased();
        Event::assertDispatchedTimes(EHealthSubmissionUpdated::class, 2);
        Event::assertDispatched(EHealthSubmissionUpdated::class, fn($event) => $event->submissionId === $wizard->get('compositionLinkId'));
        $wizard->assertSeeHtml('wire:click="checkStatus"')->assertDontSeeHtml('wire:poll')
            ->dispatch('composition-submission-updated')->assertSee(__('compositions.status.final'))->assertSee('Signed')
            ->assertSeeHtml('wire:click="loadPrintForm"');
        Livewire::withQueryParams(['job' => 'sign-job'])->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->assertSet('isReviewable', true)->assertSeeHtml('wire:click="loadPrintForm"')
            ->assertSee('Signed')->assertDontSee('wire:click="openSigningModal"', false);
    }

    public function test_detail_validation_uses_the_original_request_context_when_the_client_is_reused(): void
    {
        $patientId = (string) Str::uuid();
        $episodeId = (string) Str::uuid();
        $document = $this->previous($patientId, (string) Str::uuid());
        $compositionId = $document['identifier']['value'];
        $encounterId = $document['encounter']['value'];
        $document['episodeOfCare'] = ['value' => $episodeId];
        $this->fakeEHealth(["*/composition/$compositionId/episode/*" => Http::response($document)]);

        $api = EHealth::composition();
        $wrongEpisode = $api->getById($patientId, $compositionId, (string) Str::uuid(), $encounterId);
        $correctEpisode = $api->getById($patientId, $compositionId, $episodeId, $encounterId);

        $details = $correctEpisode->validate();
        $this->assertInstanceOf(CompositionDetails::class, $details);
        $this->assertSame($document, $details->document);
        $this->expectException(ValidationException::class);
        $wrongEpisode->validate();
    }

    public function test_continuation_maps_the_previous_record_without_reusing_its_encounter_or_violation(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        $previous = $this->storeDocument($this->previous($person->uuid, $employee->uuid), $person);

        Livewire::withQueryParams(['continueFrom' => $previous->uuid])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->assertSet('form.relatesToCode', 'appends')->assertSet('form.relatesToTargetUuid', $previous->uuid)
            ->assertSet('form.isAccident', true)->assertSet('form.eventPeriodStart', '06.09.2026')
            ->assertSet('form.eventPeriodEnd', '')->assertSet('form.treatmentViolation', null)
            ->assertSet('form.encounterUuid', '')
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')->set('form.eventPeriodEnd', '07.09.2026')
            ->call('save')->assertHasNoErrors();

        $composition = Composition::forPatient($person)->whereNull('uuid')->sole();
        $hint = $composition->relatedIdentifiers->sole();
        $this->fakeEncounters([$encounter]);
        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person', 'composition'))
            ->assertSet('form.relatesToCode', 'appends')->assertSet('form.relatesToTargetUuid', $previous->uuid)
            ->assertSet('form.eventPeriodStart', '06.09.2026')->assertSet('form.eventPeriodEnd', '07.09.2026')
            ->assertSet('form.encounterUuid', $encounter['id'])->call('delete')->assertRedirect();
        $this->assertModelMissing($hint);
        $this->assertModelExists($previous);
    }

    public static function continuationPeriods(): array
    {
        return [
            'shorten' => ['03.09.2026', '03.09.2026', false],
            'overlap' => ['03.09.2026', '15.09.2026', false],
            'last day' => ['05.09.2026', '07.09.2026', false],
            'next day' => ['06.09.2026', '07.09.2026', false],
            'gap' => ['07.09.2026', '08.09.2026', false],
            'force renewal' => ['05.09.2026', '08.09.2026', true],
        ];
    }

    #[DataProvider('continuationPeriods')]
    public function test_ehealth_determines_continuation_from_calendar_days(string $start, string $end, bool $renew): void
    {
        $this->travelTo('2026-09-07 12:00:00');
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $source = $this->previous($person->uuid, $employee->uuid);
        $previous = $this->storeDocument($source, $person, (string) Str::uuid());
        $source['event'][0]['period']['end'] = '2026-09-06T00:59:59+03:00';
        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            "*/composition/$previous->uuid/episode/*" => Http::response(['data' => $source]),
            '*/composition' => Http::response(['data' => ['id' => 'continuation-job', 'status' => 'PENDING']]),
        ]);

        Livewire::withQueryParams(['continueFrom' => $previous->uuid])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')->set('form.eventPeriodEnd', $end)
            ->set('form.eventPeriodStart', $start)->set('form.isForceRenew', $renew)->call('create')->assertHasNoErrors();

        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'POST'));
        Http::assertSent(fn($request) => $request->method() === 'POST' && !array_key_exists('relatesTo', $request->data()));
    }

    public function test_continuation_stops_when_the_previous_period_or_relationships_change(): void
    {
        $this->travelTo('2026-09-07 12:00:00');
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $source = $this->previous($person->uuid, $employee->uuid);
        $previous = $this->storeDocument($source, $person, (string) Str::uuid());
        $changedPeriod = $source;
        $changedPeriod['event'][0]['period']['end'] = '2026-09-06T20:59:59Z';
        $changedLinks = $source;
        $changedLinks['relatesTo'] = [['code' => 'appends', 'targetIdentifier' => ['value' => (string) Str::uuid()]]];
        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            "*/composition/$previous->uuid/episode/*" => Http::sequence()->push($changedPeriod)->push($changedLinks),
        ]);

        Livewire::withQueryParams(['continueFrom' => $previous->uuid])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')->set('form.eventPeriodEnd', '07.09.2026')
            ->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.status_changed'))
            ->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.status_changed'));
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
        $this->assertSame(1, Composition::count());
    }

    public function test_pregnancy_continuation_offers_fourteen_days_and_same_subject_clarification_is_unavailable(): void
    {
        $this->travelTo('2026-09-05 12:00:00');
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $employee->update(['position' => 'P34']);
        $source = $this->previous($person->uuid, $employee->uuid);
        $source['category']['coding'][0]['code'] = 'PREGNANCY';
        $source['extension'] = [];
        $previous = $this->storeDocument($source, $person, (string) Str::uuid());
        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            '*/composition' => Http::response(['data' => ['id' => 'continuation-job', 'status' => 'PENDING']]),
            "*/composition/$previous->uuid/episode/*" => Http::response(['data' => $source]),
        ]);

        Livewire::withQueryParams(['refineFrom' => $previous->uuid])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->assertSet('form.relatesToTargetUuid', null)->assertSet('form.relatesToCode', null);
        Livewire::withQueryParams(['continueFrom' => $previous->uuid])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->assertSet('form.category', 'PREGNANCY')->assertSet('form.eventPeriodStart', '06.09.2026')
            ->assertSet('pregnancyPeriodOptions', [14 => '19.09.2026'])
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')
            ->set('form.eventPeriodEnd', '14.09.2026')->call('create')->assertHasErrors(['form.guard'])
            ->set('form.eventPeriodEnd', '19.09.2026')->call('create')->assertHasNoErrors();

        Http::assertSent(static fn($request) => str_contains($request->url(), "/composition/$previous->uuid/episode/"));
        Http::assertNotSent(static fn($request) => str_contains($request->url(), 'composition_configurations'));
    }

    public function test_preperson_list_imports_unwrapped_results_for_that_patient_only(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $own = $this->previous($preperson->uuid, $employee->uuid);
        $other = $this->previous($person->uuid, $employee->uuid);
        $this->fakeEHealth(['*searchComposition*' => Http::response([$own, $other])]);

        $list = Livewire::test(PatientCompositions::class, compact('legalEntity', 'preperson'))->call('search');
        $this->assertStringEndsWith("/prepersons/$preperson->id/compositions/newborn/create", $list->get('createNewbornUrl'));
        $this->assertStringEndsWith("/prepersons/$preperson->id/compositions/temp-disability/create", $list->get('createTempDisabilityUrl'));
        $records = Repository::composition();
        $this->assertNotNull($records->findForPatientByUuid($preperson, $own['identifier']['value']));
        $this->assertNull($records->findForPatientByUuid($preperson, $other['identifier']['value']));
    }

    public function test_signed_merge_offers_each_terminal_case_and_another_doctor_can_clarify_the_whole_period(): void
    {
        $this->travelTo('2026-09-12 12:00:00');
        ['legalEntity' => $legalEntity, 'person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $doctor = (string) Str::uuid();
        $first = $this->previous($preperson->uuid, $doctor);
        $first['extension'][1]['valueString'] = 'reject_hospitalization';
        $first['extension'][] = ['valueCode' => 'TREATMENT_VIOLATION_DATE', 'valueDate' => '2026-09-02'];
        $previous = $this->storeDocument($first, $preperson, (string) Str::uuid());
        $last = $this->previous($preperson->uuid, $doctor);
        $last['relatesTo'] = [['code' => 'appends', 'targetIdentifier' => ['value' => $previous->uuid]]];
        $last['event'][0]['period'] = ['start' => '2026-09-06T00:00:01Z', 'end' => '2026-09-09T20:59:59Z'];
        $last['extension'] = [['valueCode' => 'IS_INTOXICATED', 'valueBoolean' => true]];
        $target = $this->storeDocument($last, $preperson, (string) Str::uuid());
        $other = $this->storeDocument($this->previous($preperson->uuid, $doctor), $preperson, (string) Str::uuid());
        $repository = Repository::composition();
        $this->assertTrue($repository->getClarifiableCompositions($person)->isEmpty());
        MergeRequest::create([
            'uuid' => (string) Str::uuid(), 'master_person_id' => $person->id, 'merge_person_id' => $preperson->id, 'status' => 'SIGNED',
        ]);
        $this->assertEqualsCanonicalizing([$other->uuid, $target->uuid], $repository->getClarifiableCompositions($person)->pluck('uuid')->all());
        $this->assertNull($repository->findForClarification($person, $previous->uuid));
        $this->assertTrue($repository->findForClarification($person, $target->uuid)->is($target));
        $changed = $first;
        $changed['extension'][0]['valueBoolean'] = false;
        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            "*/composition/$previous->uuid/episode/*" => Http::sequence()->push($changed)->push($first)->push($first),
            "*/composition/$target->uuid/episode/*" => Http::response($last),
            '*/composition' => Http::response(['id' => 'clarification', 'status' => 'PENDING']),
        ]);
        Livewire::withQueryParams(['refineFrom' => $target->uuid])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->assertSet('form.eventPeriodStart', '01.09.2026')->assertSet('form.eventPeriodEnd', '09.09.2026')
            ->assertSet('form.isIntoxicated', true)->assertSet('form.isAccident', true)
            ->assertSet('form.treatmentViolationDate', '02.09.2026')->assertSet('form.encounterUuid', '')
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')
            ->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.status_changed'))
            ->set('form.isAccident', false)->call('create')->assertHasErrors('form.guard')
            ->set('form.isAccident', true)->set('form.isForceRenew', true)->call('create')->assertHasNoErrors();
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'POST'));
        Http::assertSent(fn($request) => $request->method() === 'POST'
            && data_get($request->data(), 'relatesTo.code') === 'replaces'
            && data_get($request->data(), 'relatesTo.targetIdentifier.value') === $target->uuid
            && data_get($request->data(), 'author.value') === $employee->uuid
            && data_get($request->data(), 'subject.value') === $person->uuid);
    }

    public function test_clarification_excludes_a_case_replaced_through_a_secondary_link_on_the_identified_card(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $previous = $this->storeDocument($this->previous($preperson->uuid, $employee->uuid), $preperson, (string) Str::uuid());
        $repository = Repository::composition();
        $this->assertNull($repository->findForClarification($person, $previous->uuid));
        MergeRequest::create([
            'uuid' => (string) Str::uuid(), 'master_person_id' => $person->id, 'merge_person_id' => $preperson->id, 'status' => 'SIGNED',
        ]);
        $this->assertTrue($repository->findForClarification($person, $previous->uuid)->is($previous));
        $replacement = $this->previous($person->uuid, $employee->uuid);
        $replacement['relatesTo'] = [
            ['code' => 'appends', 'targetIdentifier' => ['value' => (string) Str::uuid()]],
            ['code' => 'replaces', 'targetIdentifier' => ['value' => $previous->uuid]],
        ];
        $this->storeDocument($replacement, $person, (string) Str::uuid());
        $this->assertNull($repository->findForClarification($person, $previous->uuid));
        $this->assertTrue($repository->getClarifiableCompositions($person)->isEmpty());
    }

    public function test_clarification_links_use_the_predecessor_card_only_after_a_signed_merge(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $previous = $this->storeDocument($this->previous($preperson->uuid, $employee->uuid), $preperson, (string) Str::uuid());
        $document = $this->previous($person->uuid, $employee->uuid);
        $document['relatesTo'] = [['code' => 'replaces', 'targetIdentifier' => ['value' => $previous->uuid]]];
        $record = $this->storeDocument($document, $person, (string) Str::uuid());
        $merge = MergeRequest::create([
            'uuid' => (string) Str::uuid(), 'master_person_id' => $person->id, 'merge_person_id' => $preperson->id, 'status' => 'APPROVED',
        ]);
        $url = route('prepersons.compositions.view', [$legalEntity, $preperson, $previous]);
        $registry = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))->call('viewComposition', $record->uuid)
            ->assertDontSee($url)->assertDontSee($previous->episodeOfCareUuid);
        $merge->update(['status' => 'SIGNED']);
        $registry->call('$refresh')->assertSee($url)->assertSee($previous->episodeOfCareUuid)
            ->assertSee(route('prepersons.compositions', [$legalEntity, $preperson, 'encounter' => $previous->encounterUuid]));
        $review = Livewire::test(CompositionView::class, compact('legalEntity', 'person') + ['composition' => $record])
            ->assertSee($url)->assertSee($previous->episodeOfCareUuid);

        $this->withSession([CompositionPolicy::deniedContextsKey(auth()->user(), $preperson->uuid) => [$previous->uuid => true]]);
        foreach ([$registry, $review] as $screen) {
            $screen->call('$refresh')->assertSee($previous->uuid)->assertDontSee($url)
                ->assertDontSee($previous->episodeOfCareUuid)->assertDontSee($previous->encounterUuid);
        }
    }

    public function test_denied_predecessor_blocks_clarification_before_copying_or_fetching_case_details(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person, 'employee' => $employee, 'user' => $user] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        MergeRequest::create([
            'uuid' => (string) Str::uuid(), 'master_person_id' => $person->id, 'merge_person_id' => $preperson->id, 'status' => 'SIGNED',
        ]);
        $first = $this->storeDocument($this->previous($preperson->uuid, $employee->uuid), $preperson, (string) Str::uuid());
        $last = $this->previous($preperson->uuid, $employee->uuid);
        $last['relatesTo'] = [['code' => 'appends', 'targetIdentifier' => ['value' => $first->uuid]]];
        $last['event'][0]['period'] = ['start' => '2026-09-06T00:00:01Z', 'end' => '2026-09-09T20:59:59Z'];
        $target = $this->storeDocument($last, $preperson, (string) Str::uuid());
        $this->fakeEncounters();
        $denials = CompositionPolicy::deniedContextsKey($user, $preperson->uuid);
        $this->withSession([$denials => [$first->uuid => true]]);
        $params = compact('legalEntity', 'person');
        Livewire::withQueryParams(['refineFrom' => $target->uuid])->test(CompositionCreateTempDisability::class, $params)
            ->assertSet('form.relatesToTargetUuid', null)->assertSee(__('compositions.errors.related_unreadable'));

        $this->withSession([$denials => [$target->uuid => true]]);
        Livewire::test(PatientCompositions::class, $params)->assertSet('clarifiableUnidentifiedConclusions', fn($items) => $items->isEmpty());
        Livewire::withQueryParams(['refineFrom' => $target->uuid])->test(CompositionCreateTempDisability::class, $params)
            ->assertSet('form.relatesToTargetUuid', null)->assertSee(__('compositions.errors.related_not_found'));
        Http::assertNotSent(fn($request) => str_contains($request->url(), '/composition/'));
    }

    public function test_one_denied_detail_does_not_hide_the_next_document_or_abort_the_search(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $one = $this->previous($person->uuid, $employee->uuid) + ['episodeOfCare' => ['value' => (string) Str::uuid()]];
        $two = $this->previous($person->uuid, $employee->uuid) + ['episodeOfCare' => ['value' => (string) Str::uuid()]];
        $denied = $one['identifier']['value'];
        $this->fakeEHealth([
            '*searchComposition*' => Http::response([$one, $two]),
            "*/composition/$denied/episode/*" => Http::sequence()->push(['error' => ['message' => 'Access denied']], 403)
                ->push($one + ['title' => 'Approved conclusion']),
            '*/composition/*/episode/*' => Http::response($two + ['title' => 'Available conclusion']),
        ]);
        $params = compact('legalEntity', 'person');
        Livewire::test(PatientCompositions::class, $params)->call('search')
            ->assertSee($one['episodeOfCare']['value'])->call('resetFilters')
            ->assertDontSeeHtml("viewComposition('$denied')")->assertSee('Available conclusion')
            ->call('viewComposition', $denied)->assertNotFound();
        $record = Composition::whereUuid($denied)->sole();
        $this->assertFalse(auth()->user()->can('view', [$record, $person]));
        Livewire::test(PatientCompositions::class, $params)->assertDontSeeHtml("viewComposition('$denied')")
            ->call('sync')->assertSet('deniedContexts', [])->call('viewComposition', $denied)
            ->assertSet('showDetailModal', true)->assertSee('Approved conclusion');
        $this->assertCount(2, Composition::forPatient($person)->get());
    }

    #[TestWith([CompositionAction::SIGN])]
    #[TestWith([CompositionAction::CANCEL])]
    #[TestWith([CompositionAction::ERLN_RETRY])]
    public function test_rejected_document_operations_show_errors_only_to_the_submitter_on_request(CompositionAction $action): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person, 'user' => $user] = $this->compositionFixture();
        $author = $action === CompositionAction::ERLN_RETRY ? (string) Str::uuid() : $employee->uuid;
        $document = $this->previous($person->uuid, $author);
        if ($action === CompositionAction::SIGN) {
            $document['status'] = 'PRELIMINARY';
        }
        $episode = (string) Str::uuid();
        $record = $this->storeDocument($document, $person, $episode);
        $operation = $this->pendingOperation(
            'rejected',
            $action,
            $person,
            $author,
            $record->encounterUuid,
            $episode,
            $record,
            request: ['userId' => $user->id, 'legalEntityId' => $legalEntity->id],
        );
        Repository::composition()->failSubmission($operation, ['Invalid period', 'ILLEGAL_AUTHOR_POSITION', 'Unknown rejection']);

        $params = compact('legalEntity', 'person');
        $button = "openRejectionDetails({$record->id}, {$operation->id})";
        $list = Livewire::test(PatientCompositions::class, $params)
            ->assertSee(__('compositions.async.status.failed'))->assertSeeHtml($button)
            ->assertDontSee('Invalid period')->assertDontSee('Unknown rejection')->assertDontSee(__('composition-errors.1039'))
            ->call('openRejectionDetails', $record->id, $operation->id)->assertSet('showRejectionModal', true)
            ->assertSee(__('composition-errors.1039'))->assertSee(__('errors.ehealth.messages.illegal_author_position'))
            ->assertDontSee('ILLEGAL_AUTHOR_POSITION')->assertSee('Unknown rejection');

        $denials = CompositionPolicy::deniedContextsKey($user, $person->uuid);
        session()->put("$denials.$record->uuid", [$episode, $record->encounterUuid]);
        $list->call('openRejectionDetails', $record->id, $operation->id)->assertOk()
            ->assertSee(__('compositions.errors.access_denied'))->assertDontSeeHtml($button)
            ->assertSet('showRejectionModal', false)->assertSet('rejectionDetails', [])->assertDontSee('Unknown rejection');
        session()->forget("$denials.$record->uuid");

        $other = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        Livewire::test(PatientCompositions::class, ['legalEntity' => $legalEntity, 'person' => $other])
            ->call('openRejectionDetails', $record->id, $operation->id)->assertNotFound();

        $operation->job->update(['request_data' => ['userId' => $user->id + 1] + $operation->job->request_data]);
        Livewire::test(PatientCompositions::class, $params)->assertDontSeeHtml($button)
            ->call('openRejectionDetails', $record->id, $operation->id)->assertOk()
            ->assertSee(__('compositions.errors.access_denied'))->assertSet('showRejectionModal', false)
            ->assertSet('rejectionDetails', [])->assertDontSee('Unknown rejection');
    }

    public function test_list_uses_creation_links_and_signs_a_cancellation_identifier(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture(
            scopes: ['composition:read', 'composition:search', 'composition:cancel'],
        );
        $composition = $this->storeDocument($this->previous($person->uuid, $employee->uuid) + ['date' => now()->toIso8601String()], $person, (string) Str::uuid());
        $dictionary = CompositionType::TEMP_DISABILITY->cancellationReasonDictionary();
        $reason = (string) dictionary()->basics()->byName($dictionary)->asCodeDescription()->keys()->first();
        $this->fakeSignatureService('signed');
        $this->fakeEHealth([
            '*/encounters/*' => Http::response($this->eHealthBody($this->compositionEncounter($composition->encounterUuid, $employee->uuid, $composition->episodeOfCareUuid))),
            '*/integrationData' => Http::response([['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'DONE']]),
            '*' => Http::response(['data' => ['id' => 'cancel-job', 'status' => 'PENDING']]),
        ]);

        $list = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'));
        $this->assertStringEndsWith('/compositions/newborn/create', $list->get('createNewbornUrl'));
        $this->assertStringEndsWith('/compositions/temp-disability/create', $list->get('createTempDisabilityUrl'));
        $list->call('openCancellationModal', $composition->uuid)->call('cancelComposition')
            ->assertSet('showSignatureModal', true)->assertHasErrors(['form.reason', 'form.reasonText', 'form.keyContainer', 'form.password'])
            ->set('form.reason', $reason)
            ->set('form.reasonText', 'Помилка')->set('form.knedp', 'ca-1')
            ->call('cancelComposition', base64_encode('test'), 'test')->assertHasNoErrors();

        app(SignatureProvider::class)->shouldHaveReceived('signData')->once()->withArgs(
            static fn($document) => data_get($document, 'identifier.value') === $composition->uuid
                && data_get($document, 'identifier.type.coding.0.code') === 'composition'
                && !array_key_exists('text', $document['identifier']['type'])
                && data_get($document, 'reason.coding.0.system') === 'eHealth/composition_cancellation_reasons'
                && data_get($document, 'reason.text') === 'Помилка',
        );
        $this->assertSame('cancel-job', $composition->ehealthLinks()->pending()->sole()->remoteJobId);
        Event::fake([EHealthSubmissionUpdated::class]);
        $this->fakeEHealth([
            '*/composition/job/cancel-job' => Http::response(['status' => 'DONE']),
            '*' => Http::response(['data' => array_replace($composition->toDetail(), ['status' => 'ENTERED_IN_ERROR'])]),
        ]);
        $this->runWorker('cancel-job')->assertNotReleased();
        Event::assertDispatched(EHealthSubmissionUpdated::class, fn($event) => $event->submissionId === $composition->fresh()->latestSubmission->id);
        $list->call('$refresh')->assertDontSee(__('compositions.async.pending'))->assertSee(__('compositions.messages.cancelled'));
    }

    public function test_cancellation_and_erln_retry_recheck_the_preperson_after_the_modal_opens(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture([
            'composition:read', 'composition:search', 'composition:cancel', 'composition:create',
        ]);
        $preperson = $this->compositionPreperson();
        $document = $this->previous($preperson->uuid, $employee->uuid);
        $document['category']['coding'][0]['code'] = 'CHILD_CARE';
        $document['section']['focus'] = ['value' => (string) Str::uuid()];
        $document['date'] = now()->toIso8601String();
        $record = $this->storeDocument($document, $preperson, (string) Str::uuid());
        $errors = [['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'ERROR', 'statusMessage' => 'Registry error']];
        $this->storeIntegrations($record, $errors);
        $this->fakeEHealth([
            '*/encounters/*' => Http::response($this->eHealthBody($this->compositionEncounter($record->encounterUuid, $employee->uuid, $record->episodeOfCareUuid))),
            '*/integrationData' => Http::response($errors),
        ]);

        $params = compact('legalEntity', 'preperson');
        $cancellation = Livewire::test(PatientCompositions::class, $params)->call('openCancellationModal', $record->uuid)
            ->assertSet('showSignatureModal', true);
        $retry = Livewire::test(PatientCompositions::class, $params)->call('openErlnResendModal', $record->uuid)
            ->assertSet('showErlnResendModal', true);
        $preperson->update(['status' => PrepersonStatus::INACTIVE]);

        $cancellation->call('cancelComposition')->assertOk()->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)->assertSet('form.compositionUuid', '')
            ->assertDontSee(__('preperson.policy.create_medical_events'));
        $retry->call('resendErln')->assertOk()
            ->assertSet('showErlnResendModal', false)->assertSet('resendingErlnCompositionUuid', null)
            ->assertDontSee(__('preperson.policy.create_medical_events'));
        Http::assertSentCount(2);
        $this->assertFalse($record->ehealthLinks()->exists());
    }

    public function test_erln_retry_reserves_the_document_against_cancellation_and_another_retry(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture([
            'composition:read', 'composition:search', 'composition:cancel', 'composition:create',
        ]);
        $document = $this->previous($person->uuid, $employee->uuid) + ['section' => ['focus' => ['value' => $person->uuid]], 'date' => now()->toIso8601String()];
        $record = $this->storeDocument($document, $person, (string) Str::uuid());
        $errors = [['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'ERROR', 'statusMessage' => 'Registry error']];
        $this->storeIntegrations($record, $errors);
        $this->fakeEHealth(['*/integrationData' => Http::response($errors), '*/erln' => Http::response(['id' => 'retry-job', 'status' => 'PENDING'])]);

        $otherTab = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('openErlnResendModal', $record->uuid)->assertSet('showErlnResendModal', true);
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('openErlnResendModal', $record->uuid)->call('resendErln')
            ->call('openCancellationModal', $record->uuid)->assertSet('showSignatureModal', false)
            ->call('openErlnResendModal', $record->uuid)->call('resendErln');
        $otherTab->call('resendErln')->assertOk()->assertSet('showErlnResendModal', false)
            ->assertSet('resendingErlnCompositionUuid', null)->assertSee(__('compositions.async.pending'));
        $this->assertSame(CompositionAction::ERLN_RETRY, $record->ehealthLinks()->pending()->sole()->action);
        Http::assertSentCount(2);
        Bus::assertBatchCount(1);
    }

    public function test_only_the_submitter_can_resume_a_stopped_erln_retry_even_when_someone_else_authored_the_document(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person, 'user' => $submitter] = $this->compositionFixture([
            'composition:read', 'composition:search', 'composition:create',
        ]);
        $document = $this->previous($person->uuid, (string) Str::uuid()) + ['section' => ['focus' => ['value' => $person->uuid]]];
        $record = $this->storeDocument($document, $person, (string) Str::uuid());
        $errors = [['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'ERROR', 'statusMessage' => 'Registry error']];
        $this->storeIntegrations($record, $errors);
        $this->fakeEHealth([
            '*/integrationData' => Http::response($errors),
            '*/erln' => Http::response(['id' => 'erln-job', 'status' => 'PENDING']),
            '*searchComposition*' => Http::response([]),
        ]);
        $params = compact('legalEntity', 'person');
        Livewire::test(PatientCompositions::class, $params)->call('openErlnResendModal', $record->uuid)->call('resendErln');
        Repository::composition()->suspendSubmission($record->ehealthLinks()->sole());
        Bus::fake();

        $reader = User::factory()->create();
        $reader->givePermissionToParent('composition:read', 'composition:search');
        $this->actingAs($reader);
        Livewire::test(PatientCompositions::class, $params)->call('sync')->assertSet('hasPendingAsyncJobs', false);
        Bus::assertNothingBatched();

        $this->actingAs($submitter);
        Livewire::test(PatientCompositions::class, $params)->call('sync')->assertSet('hasPendingAsyncJobs', true);
        Bus::assertBatchCount(1);
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'PATCH'));
    }

    public function test_partial_search_preserves_nested_details_and_explicit_empty_lists_clear_them(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $document = $this->previous($person->uuid, $employee->uuid);
        $document['title'] = 'Full document';
        $document['category']['text'] = 'Sickness';
        $document['date'] = '2026-09-01T09:20:31.123456+03:00';
        $document['author']['type'] = ['coding' => [['system' => 'eHealth/resources', 'code' => 'employee']], 'text' => 'Practitioner'];
        $document['section']['focus'] = ['value' => $person->uuid];
        $document['relatesTo'] = [
            ['code' => 'appends', 'targetIdentifier' => ['value' => (string) Str::uuid()]],
            ['code' => 'transforms', 'targetIdentifier' => ['value' => (string) Str::uuid()]],
        ];
        $document['event'][0]['code'] = ['coding' => [['code' => 'COMPOSITION_VALIDITY_PERIOD']]];
        $document['event'][] = ['period' => ['start' => '2026-09-06T00:00:01Z', 'end' => null]];
        $document['extension'][] = ['valueCode' => 'IS_INTOXICATED', 'valueBoolean' => false];
        $document['extension'][] = ['valueCode' => 'UNKNOWN_FIELD', 'valueString' => 'future field'];
        $stored = $this->storeDocument($document, $person);

        $summary = [
            'identifier' => $document['identifier'], 'status' => 'AMENDED',
            'type' => ['text' => 'Temporary disability'],
            'category' => ['coding' => [['code' => 'SICKNESS']]],
            'author' => ['value' => $employee->uuid],
        ];
        $this->fakeEHealth(['*searchComposition*' => Http::response($this->eHealthBody([$summary]))]);
        $results = EHealth::composition()->getBySearchParams(['subject' => $person->uuid])->validate();
        $this->assertInstanceOf(CompositionGetMany::class, $results);
        $details = $results->sole();
        $this->assertInstanceOf(CompositionDetails::class, $details);
        $this->assertInstanceOf(EhealthCodeableConcept::class, $details->get('category'));
        $data = objectMapper()->map($details, new CompositionData($person));
        $this->assertNull($data->typeCode);
        $this->assertSame('SICKNESS', $data->categoryCode);
        $updated = Repository::composition()->syncOne($person, $data);
        $this->assertFalse($details->has('subject'));
        $this->assertFalse($details->get('category')['coding'][0]->has('system'));
        $this->assertSame($stored->id, $updated->id);
        $this->assertSame('AMENDED', $updated->status->value);
        $this->assertSame('Full document', $updated->title);
        $this->assertStringContainsString('06:20:31.123456', $updated->getRawOriginal('date'));
        $this->assertSame('Practitioner', $updated->author->type->sole()->text);
        $this->assertSame(CompositionType::TEMP_DISABILITY, $updated->type);
        $this->assertSame('Temporary disability', $updated->typeConcept->text);
        $this->assertSame('Sickness', $updated->categoryConcept->text);
        $this->assertSame('COMPOSITION_CATEGORIES', $updated->categoryConcept->coding->sole()->system);
        $this->assertSame($person->uuid, $updated->sectionFocusUuid);
        $this->assertSame(['appends', 'transforms'], $updated->relatedIdentifiers->pluck('pivot.code')->all());
        $this->assertSame(data_get($document, 'relatesTo.*.targetIdentifier.value'), $updated->relatedIdentifiers->pluck('value')->all());
        $this->assertTrue($updated->isAccident);
        $this->assertFalse($updated->isIntoxicated);
        $this->assertCount(2, $updated->events);
        $this->assertSame('COMPOSITION_EVENTS', $updated->events[0]->code->coding->sole()->system);
        $this->assertSame('05.09.2026', $updated->eventPeriodEndDate);
        $this->assertStringStartsWith('2026-09-06', $updated->events[1]->period->getRawOriginal('start'));
        $secondPeriod = $updated->events[1]->period;
        $target = $updated->relatedIdentifiers->last();
        $targetType = $target->type->sole();
        $coding = $targetType->coding->sole();

        $empty = $summary + ['title' => null, 'date' => null, 'event' => [], 'extension' => [], 'relatesTo' => null];
        $cleared = $this->storeDocument($empty, $person);
        $this->assertNull($cleared->title);
        $this->assertNull($cleared->date);
        $this->assertNull($cleared->isAccident);
        $this->assertCount(0, $cleared->relatedIdentifiers);
        $this->assertArrayNotHasKey('relatesTo', $cleared->toDetail());
        $this->assertCount(0, $cleared->events);
        $this->assertNull($cleared->eventPeriod);
        $this->assertModelMissing($secondPeriod);
        $this->assertModelMissing($target);
        $this->assertModelMissing($targetType);
        $this->assertModelMissing($coding);
    }

    public function test_list_uses_the_record_context_for_integration_and_the_unmodified_print_form(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $document = $this->previous($person->uuid, $employee->uuid);
        $episodeId = (string) Str::uuid();
        $record = $this->storeDocument($document, $person, $episodeId);
        $url = "*/patients/$person->uuid/composition/$record->uuid/episode/$episodeId/encounter/" . $document['encounter']['value'];
        $html = '<html><body>Medical conclusion</body></html>';
        $this->fakeEHealth([
            "$url/integrationData" => Http::response($this->eHealthBody([
                ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'SUCCESS', 'details' => ['SL_NUM' => '001-23']],
                ['component' => 'DIIA', 'type' => 'NOTIFICATION', 'taskStatus' => 'PENDING'],
            ])),
            "$url/printForm?templateId=1001" => Http::response($html, 200, ['Content-Type' => 'text/html']),
        ]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('refreshIntegration', $record->uuid)
            ->assertSeeHtml('wire:click="loadPrintForm(')
            ->assertSet('showDetailModal', true)->assertSee(__('compositions.integration.title'))
            ->assertSee('001-23')->assertSee('DIIA')->assertSee('PENDING')
            ->call('closeDetailModal')->assertDontSee('DIIA')->assertSee('001-23')
            ->call('loadPrintForm', $record->uuid)
            ->assertSet('printFormHtml', $html);
        $this->assertSame('001-23', $record->fresh()->erln->recordNumber);
    }

    public function test_integration_refresh_maps_the_record_number_and_replaces_prior_results(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $record = $this->storeDocument($this->previous($person->uuid, $employee->uuid), $person);
        $item = ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD'];
        $this->storeIntegrations($record, [$item + ['integrationStatus' => 'ERROR', 'statusMessage' => 'Pending retry']]);
        $this->assertSame('Pending retry', $record->erln->statusMessage);

        $this->storeIntegrations($record, [$item + [
            'integrationStatus' => 'SUCCESS', 'taskStatus' => 'DONE', 'details' => ['SL_NUM' => '001-23'],
            'updatedAt' => '2026-09-01T09:00:00Z',
        ]]);
        $this->assertCount(1, $record->integrations);
        $this->assertSame('001-23', $record->erln->recordNumber);
        $this->assertSame('SUCCESS', $record->erln->integrationStatus);
        $this->assertSame('DONE', $record->erln->taskStatus);
        $this->assertNull($record->erln->statusMessage);
        $this->assertSame('2026-09-01', $record->erln->ehealthUpdatedAt->toDateString());
    }

    private function previous(string $subject, string $author): array
    {
        return [
            'identifier' => ['value' => (string) Str::uuid()],
            'status' => 'FINAL',
            'type' => ['coding' => [['code' => 'TEMP_DISABILITY', 'system' => 'COMPOSITION_TYPES']]],
            'category' => ['coding' => [['code' => 'SICKNESS']]],
            'subject' => ['value' => $subject],
            'author' => ['value' => $author],
            'encounter' => ['value' => (string) Str::uuid()],
            'event' => [['period' => ['start' => '2026-09-01T00:00:01Z', 'end' => '2026-09-05T20:59:59Z']]],
            'extension' => [
                ['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => true],
                ['valueCode' => 'TREATMENT_VIOLATION', 'valueString' => 'TEST'],
            ],
        ];
    }
}
