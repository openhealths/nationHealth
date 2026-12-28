<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Livewire\Composition\CompositionCreateNewborn;
use App\Livewire\Composition\CompositionView;
use App\Livewire\Person\Records\PatientCompositions;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Models\Preperson;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Birth conclusion (МВН) — TV 3.8.1.
 *
 * Focuses on the preperson/newborn path that hits the local compositions table before
 * any eHealth write (duplicate guard) and on FHIR-shaped local persistence.
 */
class CompositionCreateNewbornTest extends TestCase
{
    use CompositionTestFixtures;
    use RefreshCompositionDatabase;
    use StoresCompositionDocuments;

    public function test_compositions_table_exists_after_install_migrations(): void
    {
        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasTable('compositions'),
            'artisan install/update must create compositions (FHIR shape).',
        );
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('compositions', 'type_id'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('compositions', 'subject_id'));
        $this->assertFalse(
            \Illuminate\Support\Facades\Schema::hasColumn('compositions', 'subject_uuid'),
            'Scalar subject_uuid must not be the canonical column.',
        );
    }

    public function test_local_duplicate_guard_queries_subject_identifier_not_a_missing_column(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $mother] = $this->compositionFixture(
            ['composition:create', 'composition:read'],
        );

        $newborn = $this->compositionPreperson();
        $this->storeActiveBirthConclusion($newborn);

        $component = Livewire::test(CompositionCreateNewborn::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $newborn,
        ]);

        $this->assertTrue(
            $component->get('hasExistingActiveBirthConclusion'),
            'An active local birth conclusion for this preperson must be detected via subject.value.',
        );
    }

    public function test_submission_is_blocked_when_a_local_birth_conclusion_already_exists(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $mother, 'employee' => $author] = $this->compositionFixture(['composition:create', 'person:read']);

        $newborn = $this->compositionPreperson();
        $this->storeActiveBirthConclusion($newborn);

        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $author->uuid)]),
            '*authentication_methods*' => Http::response($this->eHealthBody([['id' => (string) Str::uuid(), 'type' => 'OTP']])),
        ]);
        Livewire::test(CompositionCreateNewborn::class, ['legalEntity' => $legalEntity, 'preperson' => $newborn])
            ->call('selectMother', $mother->id)->call('selectEncounter', $encounter)->call('skipAuthMethod')
            ->set('form.newbornBirthDate', now()->format(config('app.date_format')))
            ->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.newborn_duplicate'));
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
    }

    public function test_a_preliminary_birth_conclusion_without_a_mother_cannot_open_from_the_newborn_card(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $author] = $this->compositionFixture([
            'composition:create', 'composition:read', 'composition:search', 'composition:sign',
        ]);
        $preperson = $this->compositionPreperson();
        $record = $this->storeDocument([
            'identifier' => ['value' => (string) Str::uuid()],
            'status' => 'PRELIMINARY',
            'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => 'NEWBORN']]],
            'author' => ['value' => $author->uuid],
            'encounter' => ['value' => (string) Str::uuid()],
            'subject' => ['value' => $preperson->uuid],
        ], $preperson, (string) Str::uuid());

        Livewire::withQueryParams(['draft' => $record->uuid])
            ->test(CompositionCreateNewborn::class, compact('legalEntity', 'preperson'))
            ->assertNotFound();
    }

    public function test_imported_birth_draft_reopens_only_for_its_mother_and_newborn_and_rechecks_the_focus_before_signing(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $mother, 'employee' => $author] = $this->compositionFixture([
            'composition:create', 'composition:read', 'composition:search', 'composition:sign',
        ]);
        $newborn = $this->compositionPreperson();
        $otherMother = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '2000-01-01', 'gender' => 'FEMALE']);
        $document = [
            'identifier' => ['value' => (string) Str::uuid()], 'status' => 'PRELIMINARY', 'title' => 'МВН-123',
            'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => 'NEWBORN']]],
            'author' => ['value' => $author->uuid], 'encounter' => ['value' => (string) Str::uuid()],
            'subject' => ['value' => $newborn->uuid], 'section' => ['focus' => ['value' => $mother->uuid]],
        ];
        $record = $this->storeDocument($document, $newborn, (string) Str::uuid());
        Livewire::test(PatientCompositions::class, ['legalEntity' => $legalEntity, 'preperson' => $newborn])
            ->assertSee('?draft=' . $record->uuid);
        $open = fn(array $card) => Livewire::withQueryParams(['draft' => $record->uuid])->test(CompositionCreateNewborn::class, [
            'legalEntity' => $legalEntity, ...$card,
        ]);
        $open(['person' => $otherMother])->assertNotFound();
        $open(['preperson' => $this->compositionPreperson()])->assertNotFound();
        $open(['preperson' => $newborn])->assertSee('МВН-123')
            ->assertSeeHtml('href="' . route('prepersons.compositions.newborn.create', [$legalEntity, $newborn]) . '"')
            ->assertDontSeeHtml('wire:click="clearMother"')->assertSet('form.sectionFocusUuid', $mother->uuid);
        $this->fakeSignatureService();
        $this->fakeEHealth([
            "*/composition/$record->uuid/episode/*" => Http::sequence()
                ->push(array_replace($document, ['section' => ['focus' => ['value' => $otherMother->uuid]]]))->push($document),
            '*/sign' => Http::response(['id' => 'sign-birth', 'status' => 'PENDING']),
        ]);
        $open(['person' => $mother])->assertSeeHtml('wire:click="openSigningModal"')
            ->assertSeeHtml('href="' . route('persons.compositions.newborn.create', [$legalEntity, $mother]) . '"')
            ->assertDontSeeHtml('wire:click="clearNewborn"')->assertSet('form.subjectUuid', $newborn->uuid)
            ->call('openSigningModal')->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('test'), 'test')->assertSee(__('compositions.errors.created_unreadable'))
            ->assertSet('showSignatureModal', false)->call('openSigningModal')
            ->call('sign', base64_encode('test'), 'test')->assertRedirect(route('persons.compositions.view', [$legalEntity, $mother, $record]));
        $this->assertSame('sign-birth', $record->latestSubmission->remoteJobId);
        $this->assertSame($newborn->id, $record->ehealthLinks()->sole()->linkable->prepersonId);
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'PATCH'));
    }

    public function test_birth_review_rechecks_the_original_mother_and_newborn_access_before_printing(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person, 'employee' => $author, 'user' => $user] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $composition = $this->storeDocument([
            'identifier' => ['value' => (string) Str::uuid()], 'status' => 'FINAL',
            'type' => ['coding' => [['code' => 'NEWBORN']]],
            'author' => ['value' => $author->uuid], 'encounter' => ['value' => (string) Str::uuid()],
            'subject' => ['value' => $preperson->uuid], 'section' => ['focus' => ['value' => $person->uuid]],
        ], $preperson, (string) Str::uuid());
        $this->fakeEHealth([]);
        $babyView = Livewire::test(CompositionView::class, compact('legalEntity', 'preperson', 'composition'))->assertOk();
        $motherView = Livewire::test(CompositionView::class, compact('legalEntity', 'person', 'composition'))->assertOk();

        $composition->sectionFocus()->update(['value' => (string) Str::uuid()]);
        $babyView->call('loadPrintForm')->assertNotFound();
        $composition->sectionFocus()->update(['value' => $person->uuid]);

        $user->roles->sole()->syncPermissions(['composition:create']);
        $user->revokePermissionTo('preperson:read');
        $this->actingAs($user->fresh());
        $motherView->call('loadPrintForm')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_store_local_persists_a_birth_conclusion_in_fhir_shape(): void
    {
        $newborn = $this->compositionPreperson();
        $motherUuid = (string) Str::uuid();
        $compositionUuid = (string) Str::uuid();
        $encounterUuid = (string) Str::uuid();

        $stored = $this->storeDocument(
            [
                'identifier' => ['value' => $compositionUuid],
                'status' => 'FINAL',
                'title' => 'МВН-1',
                'date' => '2026-08-13T10:00:00Z',
                'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => 'NEWBORN']]],
                'category' => ['coding' => [['system' => 'COMPOSITION_CATEGORIES', 'code' => 'LIVE_BIRTH']]],
                'subject' => [
                    'value' => $newborn->uuid,
                    'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'preperson']]],
                ],
                'encounter' => [
                    'value' => $encounterUuid,
                    'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'encounter']]],
                ],
                'section' => [
                    'focus' => [
                        'value' => $motherUuid,
                        'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'person']]],
                    ],
                ],
                'event' => [[
                    'period' => ['start' => '2026-08-13T00:00:01Z', 'end' => null],
                ]],
                'extension' => [
                    ['valueCode' => 'NEWBORN_BIRTH_DATE', 'valueDate' => '2026-08-13'],
                    ['valueCode' => 'NEWBORN_SEX', 'valueString' => 'MALE'],
                ],
            ],
            $newborn,
        );

        $this->assertNotNull($stored);
        $this->assertSame($compositionUuid, $stored->uuid);
        $this->assertSame($newborn->id, $stored->preperson_id);
        $this->assertSame(CompositionType::NEWBORN, $stored->type);
        $this->assertSame($newborn->uuid, $stored->subjectUuid);
        $this->assertSame($motherUuid, $stored->sectionFocusUuid);
        $this->assertSame($encounterUuid, $stored->encounterUuid);
        $this->assertNotNull($stored->type_id);
        $this->assertNotNull($stored->subject_id);
        $this->assertDatabaseHas('identifiers', ['id' => $stored->subject_id, 'value' => $newborn->uuid]);
    }

    public function test_entered_in_error_birth_conclusion_does_not_count_as_a_local_duplicate(): void
    {
        ['legalEntity' => $legalEntity] = $this->compositionFixture();
        $newborn = $this->compositionPreperson();
        $this->storeActiveBirthConclusion($newborn, CompositionStatus::ENTERED_IN_ERROR);

        $component = Livewire::test(CompositionCreateNewborn::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $newborn,
        ]);

        $this->assertFalse($component->get('hasExistingActiveBirthConclusion'));
    }

    public function test_birth_registration_ignores_conclusions_for_a_different_child_or_type(): void
    {
        ['legalEntity' => $legalEntity] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $this->storeActiveBirthConclusion($this->compositionPreperson());
        $this->storeDocument([
            'identifier' => ['value' => (string) Str::uuid()], 'status' => 'FINAL',
            'type' => ['coding' => [['code' => 'TEMP_DISABILITY']]],
            'subject' => ['value' => $preperson->uuid],
        ], $preperson);

        Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'preperson'))
            ->assertSet('hasExistingActiveBirthConclusion', false);
    }

    public function test_newborn_details_are_prefilled_from_either_patient_card(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $preperson->update(['birth_date' => '2026-08-13']);
        $this->fakeEncounters();

        $fromNewborn = Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'preperson'))
            ->assertSet('form.sectionFocusUuid', '');
        $fromMother = Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'person'))
            ->call('selectNewborn', $preperson->id)->assertSet('form.sectionFocusUuid', $person->uuid);

        foreach ([$fromNewborn, $fromMother] as $wizard) {
            $wizard->assertSet('form.subjectUuid', $preperson->uuid)->assertSet('newbornFullName', $preperson->fullName)
                ->assertSet('form.newbornBirthDate', '13.08.2026')->assertSet('form.newbornSex', 'MALE');
        }
    }

    public function test_encounter_cannot_be_selected_before_the_mother_is_identified(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $mother] = $this->compositionFixture(['composition:create', 'person:read']);
        $newborn = $this->compositionPreperson();
        $encounterUuid = (string) Str::uuid();

        $this->fakeEHealth([
            '*authentication_methods*' => Http::response($this->eHealthBody([]), 200),
            '*' => Http::response($this->eHealthBody([
                $this->compositionEncounter($encounterUuid, $employee->uuid),
            ]), 200),
        ]);

        $component = Livewire::test(CompositionCreateNewborn::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $newborn,
        ]);

        $component->call('selectEncounter', $encounterUuid)
            ->assertSet('selectedEncounter', null)
            ->assertSet('form.encounterUuid', '');

        $component->call('selectMother', $mother->id)
            ->call('selectEncounter', $encounterUuid)
            ->assertSet('form.sectionFocusUuid', $mother->uuid)
            ->assertSet('form.encounterUuid', $encounterUuid)
            ->assertSet('hasAuthenticationChoice', false);
    }

    public function test_changing_the_mother_preserves_the_masked_birth_date_and_reloads_authentication(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $mother] = $this->compositionFixture(['composition:create', 'person:read']);
        $preperson = $this->compositionPreperson();
        $other = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1997-03-04', 'gender' => 'FEMALE']);
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $method = (string) Str::uuid();
        $this->fakeEHealth([
            '*/encounters?*' => Http::response($this->eHealthBody([$encounter])),
            "*/$mother->uuid/authentication_methods*" => Http::response($this->eHealthBody([['id' => $method, 'type' => 'OTP', 'alias' => 'Previous contact']])),
            "*/$other->uuid/authentication_methods*" => Http::response($this->eHealthBody([['id' => (string) Str::uuid(), 'type' => 'OFFLINE']])),
        ]);

        Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'preperson'))
            ->assertSee(__('compositions.create_newborn.identify_mother'))->assertDontSeeHtml('id="form.newbornBirthDate"')
            ->call('selectMother', $mother->id)->call('selectEncounter', $encounter['id'])
            ->assertSeeHtml('id="form.newbornBirthDate"')->assertSeeHtml('datepicker-input')->assertDontSeeHtml('type="date"')
            ->assertSeeHtml('datepicker-format="' . frontendDateFormat() . '"')
            ->set('form.newbornBirthDate', '13.08.2026')->call('selectAuthMethod', $method)->assertSee('Previous contact')
            ->call('selectMother', $other->id)->assertSet('form.sectionFocusUuid', $other->uuid)
            ->assertSet('form.newbornBirthDate', '13.08.2026')->assertSee('13.08.2026')
            ->assertSet('form.informWithUuid', null)->assertSet('isReadyToSave', false)
            ->assertDontSee('Previous contact')->assertSet('authMethods.0.type', 'OFFLINE')
            ->call('selectAuthMethod', $method)->assertHasErrors('form.informWithUuid');
    }

    public function test_skipping_auth_waits_for_both_patients_and_a_selected_encounter(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture(['composition:create', 'person:read']);
        $preperson = $this->compositionPreperson();
        $this->fakeEHealth(['*/encounters?*' => Http::response($this->eHealthBody([]))]);

        Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'person'))
            ->call('skipAuthMethod')->assertSee(__('compositions.errors.counterpart_required_before_encounter'))
            ->assertSet('selectedEncounter', null);
        Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'preperson'))
            ->call('skipAuthMethod')->assertSee(__('compositions.errors.counterpart_required_before_encounter'))
            ->assertSet('selectedEncounter', null)
            ->call('selectMother', $person->id)->assertSet('form.sectionFocusUuid', $person->uuid)
            ->call('skipAuthMethod')
            ->assertSet('selectedEncounter', null)
            ->assertSet('form.informWithUuid', null);
        Http::assertNotSent(fn($request) => str_contains($request->url(), 'authentication_methods'));
    }

    public function test_local_encounter_id_in_the_query_resolves_to_its_uuid(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $mother] = $this->compositionFixture([
            'composition:create', 'person:read', 'composition:read', 'composition:sign',
        ]);
        $newborn = $this->compositionPreperson();
        $encounterUuid = (string) Str::uuid();

        $episode = Identifier::create(['value' => (string) Str::uuid()]);
        $class = \App\Models\MedicalEvents\Sql\Coding::create([
            'system' => 'eHealth/encounter_classes',
            'code' => 'INPATIENT',
        ]);
        $type = CodeableConcept::create(['text' => null]);
        $type->coding()->create([
            'system' => 'eHealth/encounter_types',
            'code' => 'AMB',
        ]);

        $local = \App\Models\MedicalEvents\Sql\Encounter::create([
            'uuid' => $encounterUuid,
            'status' => 'finished',
            'preperson_id' => $newborn->id,
            'episode_id' => $episode->id,
            'ehealth_inserted_at' => '2026-08-02T09:00:00Z',
            'class_id' => $class->id,
            'type_id' => $type->id,
        ]);

        $this->fakeEncounters([$this->compositionEncounter($encounterUuid, $employee->uuid, $episode->value)]);

        Livewire::withQueryParams(['encounter' => (string) $local->id])
            ->test(CompositionCreateNewborn::class, [
                'legalEntity' => $legalEntity,
                'preperson' => $newborn,
            ])
            ->call('selectMother', $mother->id)
            ->assertSet('form.encounterUuid', $encounterUuid)
            ->assertSet('hasAuthenticationChoice', false);

        $this->fakeEHealth([]);
        $record = $this->storeDocument([
            'identifier' => ['value' => (string) Str::uuid()], 'status' => 'PRELIMINARY',
            'type' => ['coding' => [['code' => 'NEWBORN', 'system' => 'COMPOSITION_TYPES']]],
            'author' => ['value' => $employee->uuid], 'encounter' => ['value' => $encounterUuid],
            'subject' => ['value' => $newborn->uuid], 'section' => ['focus' => ['value' => $mother->uuid]],
        ], $newborn, $episode->value);
        $legacy = Livewire::withQueryParams(['draft' => $record->uuid])->test(CompositionCreateNewborn::class, ['legalEntity' => $legalEntity, 'person' => $mother]);
        $legacy
            ->assertSet('selectedEncounter.class.code', 'INPATIENT')->assertSee('02.08.2026')->assertSee($newborn->fullName);
        Http::assertNothingSent();
    }

    public function test_birth_conclusion_uses_the_selected_encounters_author_instead_of_the_first_employee(): void
    {
        [$component, $author, $encounterUuid] = $this->birthConclusionWithSecondAuthor();

        $component->assertSee('Автор взаємодії')
            ->assertSee('Лікар-акушер-гінеколог')
            ->assertSet('selectedEncounter.authorUuid', $author->uuid)
            ->call('create')
            ->assertHasNoErrors();
        $this->followCompositionRedirect($component)->assertSet('asyncJobId', 'birth-job');

        Http::assertSent(static fn($request): bool
            => $request->method() === 'POST'
            && str_ends_with($request->url(), '/composition')
            && data_get($request->data(), 'author.value') === $author->uuid
            && data_get($request->data(), 'encounter.value') === $encounterUuid
            && data_get($request->data(), 'type.coding.0.code') === 'NEWBORN');
    }

    public function test_birth_job_stores_the_newborn_fields_and_selected_author_without_a_raw_snapshot(): void
    {
        [$component, $author, $encounterUuid] = $this->birthConclusionWithSecondAuthor();
        $component = $this->followCompositionRedirect($component->call('create')->assertHasNoErrors());
        $compositionUuid = (string) Str::uuid();
        $newbornUuid = $component->get('form.subjectUuid');
        $this->fakeEHealth([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE',
                'links' => [['href' => "/composition/$compositionUuid"]]]]),
            '*integrationData*' => Http::response(['data' => []]),
            '*' => Http::response([
                'identifier' => ['value' => $compositionUuid], 'status' => 'PRELIMINARY', 'title' => 'МВН',
                'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => 'NEWBORN']]],
                'category' => ['coding' => [['system' => 'COMPOSITION_CATEGORIES', 'code' => 'LIVE_BIRTH']]],
                'author' => ['value' => $author->uuid], 'encounter' => ['value' => $encounterUuid],
                'subject' => ['value' => $newbornUuid],
                'section' => ['focus' => ['value' => $component->get('form.sectionFocusUuid')]],
                'extension' => [
                    ['valueCode' => 'NEWBORN_BIRTH_DATE', 'valueDate' => now()->format('Y-m-d')],
                    ['valueCode' => 'NEWBORN_SEX', 'valueString' => 'MALE'],
                ],
            ]),
        ]);
        $this->assertNull(Composition::whereUuid($compositionUuid)->first());
        $draft = Composition::sole();
        $this->assertSame(CompositionStatus::DRAFT, $draft->status);
        $this->assertSame($newbornUuid, $draft->preperson->uuid);
        $this->assertSame($component->get('form.sectionFocusUuid'), $draft->sectionFocusUuid);
        $this->assertSame($component->get('form.newbornBirthDate'), $draft->eventPeriodStartDate);
        $this->assertSame($component->get('form.newbornSex'), $draft->newbornSex);
        $this->compositionJob('birth-job')->handle();
        $component->dispatch('composition-submission-updated')->assertSeeHtml('wire:click="loadPrintForm"')
            ->assertSee(__('compositions.create_newborn.created'))
            ->assertSee('alert-message fixed top-6 right-2', false)
            ->assertDontSee('status-alert-green', false)
            ->assertNotDispatched('flashMessage');
        $component->dispatch('composition-submission-updated')->assertDontSee(__('compositions.create_newborn.created'));
        $composition = Composition::whereUuid($compositionUuid)->firstOrFail();
        $this->assertSame($draft->id, $composition->id);
        $this->assertSame(CompositionType::NEWBORN, $composition->type);
        $this->assertSame($author->uuid, $composition->authorUuid);
        $this->assertSame($newbornUuid, $composition->preperson->uuid);
        $this->assertNull($composition->personId);
        $this->assertSame(now()->format('Y-m-d'), $composition->newbornBirthDate->format('Y-m-d'));
        $this->assertSame('MALE', $composition->newbornSex);
        $this->assertSame('DONE', $composition->latestSubmission->resultStatus);
        $this->assertArrayNotHasKey('data', $composition->getAttributes());
    }

    public function test_newborn_date_and_sex_must_match_the_selected_child_before_submission(): void
    {
        [$component] = $this->birthConclusionWithSecondAuthor();
        $newborn = Preperson::findOrFail($component->get('prepersonId'));
        $newborn->update(['birth_date' => today()->subDay()->toDateString()]);
        $component->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.newborn_demographics'))
            ->set('form.newbornBirthDate', $newborn->birthDate)->set('form.newbornSex', 'FEMALE')
            ->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.newborn_demographics'));
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
    }

    public function test_birth_conclusion_rejects_a_changed_encounter_after_selection(): void
    {
        [$component] = $this->birthConclusionWithSecondAuthor();

        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        $component->set('form.encounterUuid', (string) Str::uuid());
    }

    public function test_birth_conclusion_rechecks_the_selected_authors_eligibility_before_submission(): void
    {
        [$component, $author] = $this->birthConclusionWithSecondAuthor();
        $author->update(['is_active' => false]);

        $component->call('create')->assertSet('asyncJobId', null);

        Http::assertNotSent(static fn($request): bool => $request->method() === 'POST');
    }

    public function test_birth_conclusion_requires_a_primary_authentication_method_even_when_informing_is_skipped(): void
    {
        foreach ([[], [['id' => 'bbbbbbbb-0000-4000-8000-000000000002', 'type' => 'THIRD_PERSON']]] as $methods) {
            [$component, $author, $encounterUuid, $encounter] = $this->birthConclusionWithSecondAuthor();
            $this->fakeEHealth([
                '*authentication_methods*' => Http::response($this->eHealthBody($methods)),
                ...$this->encounterRoutes([$encounter]),
                '*' => Http::response($this->eHealthBody([])),
            ]);
            $component->call('create')->assertHasErrors('form.guard')
                ->assertSet('asyncJobId', null)->assertSee(__('compositions.errors.primary_auth_method_required'));
            $component->call('selectEncounter', $encounterUuid)->call('skipAuthMethod')
                ->assertSet('isReadyToSave', false)
                ->assertSee(__('compositions.errors.primary_auth_method_required'));
            Http::assertNotSent(static fn($request): bool => $request->method() === 'POST');
        }
    }

    private function birthConclusionWithSecondAuthor(): array
    {
        ['legalEntity' => $legalEntity, 'employee' => $firstAuthor, 'person' => $mother, 'user' => $user]
            = $this->compositionFixture(['composition:create', 'composition:read', 'composition:search', 'person:read']);
        $author = $firstAuthor->replicate();
        $author->uuid = (string) Str::uuid();
        $author->position = 'P6';
        $author->save();
        $user->employees()->attach($author->id);
        $this->assertEqualsCanonicalizing(
            [$firstAuthor->uuid, $author->uuid],
            $user->getConclusionAuthorEmployees(CompositionType::NEWBORN)->pluck('uuid')->all(),
        );

        $ineligibleAuthor = $firstAuthor->replicate();
        $ineligibleAuthor->uuid = (string) Str::uuid();
        $ineligibleAuthor->position = 'P56';
        $ineligibleAuthor->save();

        $newborn = $this->compositionPreperson();
        $encounterUuid = (string) Str::uuid();
        $encounter = $this->compositionEncounter($encounterUuid, $author->uuid);
        $this->fakeEHealth([
            ...$this->encounterRoutes([
                $encounter,
                $this->compositionEncounter((string) Str::uuid(), $ineligibleAuthor->uuid),
                $this->compositionEncounter((string) Str::uuid(), (string) Str::uuid()),
            ]),
            '*authentication_methods*' => Http::response($this->eHealthBody([['id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'type' => 'OFFLINE']])),
            '*/composition' => Http::response(['data' => ['id' => 'birth-job', 'status' => 'PENDING']]),
            '*' => Http::response($this->eHealthBody([])),
        ]);

        $component = Livewire::test(CompositionCreateNewborn::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $newborn,
        ])->call('selectMother', $mother->id);

        $this->assertSame([$encounterUuid], $component->get('availableEncounters')->pluck('uuid')->all());

        $component->call('selectEncounter', $encounterUuid)
            ->call('skipAuthMethod')
            ->set('form.newbornBirthDate', now()->format(config('app.date_format')))
            ->set('form.newbornSex', 'MALE');

        return [$component, $author, $encounterUuid, $encounter];
    }

    private function storeActiveBirthConclusion(
        Preperson $newborn,
        CompositionStatus $status = CompositionStatus::FINAL,
    ): Composition {
        $typeConcept = CodeableConcept::create(['text' => null]);
        $typeConcept->coding()->create([
            'system' => 'COMPOSITION_TYPES',
            'code' => CompositionType::NEWBORN->value,
        ]);

        $subject = Identifier::create(['value' => $newborn->uuid]);

        return Composition::create([
            'uuid' => (string) Str::uuid(),
            'preperson_id' => $newborn->id,
            'status' => $status->value,
            'title' => 'МВН',
            'type_id' => $typeConcept->id,
            'subject_id' => $subject->id,
            'date' => now(),
        ]);
    }
}
