<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Preperson\Status;
use App\Livewire\Composition\CompositionCreateNewborn;
use App\Livewire\Composition\CompositionCreateTempDisability;
use App\Livewire\Person\Records\PatientCompositions;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class CompositionDraftTest extends TestCase
{
    use CompositionTestFixtures;
    use RefreshCompositionDatabase;

    public function test_save_reopen_edit_and_submit_use_one_record_and_only_submission_writes_to_ehealth(): void
    {
        $this->travelTo('2026-09-05 12:00:00');
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture(
            ['composition:create', 'composition:search', 'patient_summary:read'],
            'ehealth',
        );
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        $params = compact('legalEntity', 'person');
        $wizard = Livewire::test(CompositionCreateTempDisability::class, $params)
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')
            ->set('form.eventPeriodStart', '01.09.2026')->set('form.eventPeriodEnd', '31.08.2026')
            ->call('save')->assertHasErrors('form.eventPeriodEnd');
        $this->assertFalse(Composition::forPatient($person)->exists());
        $this->fakeEHealth([]);
        $wizard->set('form.eventPeriodEnd', '05.09.2026')->set('form.isAccident', true)->call('save')->assertHasNoErrors();
        $composition = Composition::forPatient($person)->sole();
        $params['composition'] = $composition;
        $view = route('persons.compositions.view', $params);
        $edit = route('persons.compositions.edit', $params);
        $wizard->assertRedirect($view);
        $this->assertSame(CompositionStatus::DRAFT, $composition->status);
        $this->assertNull($composition->uuid);
        $this->assertNull($composition->latestSubmission);
        $this->assertSame($encounter['episode']['identifier']['value'], $composition->episodeOfCareUuid);
        $this->get($view)->assertOk()->assertSee('05.09.2026')->assertSee($edit);
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))->assertSee($edit)->assertSee($view);
        Http::assertNothingSent();

        $this->fakeEncounters([$encounter]);
        $this->get($edit)->assertOk()->assertSeeLivewire(CompositionCreateTempDisability::class);
        Livewire::test(CompositionCreateTempDisability::class, $params)
            ->assertSet('form.eventPeriodEnd', '05.09.2026')->assertSet('form.isAccident', true)
            ->set('form.isAccident', false)->set('form.eventPeriodEnd', '07.09.2026')
            ->call('save')->assertHasNoErrors()->assertRedirect($view);
        $this->assertSame('07.09.2026', $composition->refresh()->eventPeriodEndDate);
        $this->assertFalse($composition->isAccident);
        $this->assertSame(1, $composition->events()->count());
        $stale = Livewire::test(CompositionCreateTempDisability::class, $params);
        $editor = Livewire::test(CompositionCreateTempDisability::class, $params)->set('form.eventPeriodEnd', '08.09.2026');
        $this->fakeEHealth($this->encounterRoutes([$encounter]) + ['*/composition' => function ($request) use ($composition) {
            $this->assertSame('08.09.2026', $composition->fresh()->eventPeriodEndDate);
            $this->assertSame('2026-09-08T20:59:59Z', data_get($request->data(), 'event.0.period.end'));

            return Http::response(['id' => 'saved-job', 'status' => 'PENDING']);
        }]);
        $review = route('persons.compositions.temp-disability.create', [$legalEntity, $person, 'job' => 'saved-job']);
        $editor->call('create')->assertHasNoErrors()->assertRedirect($review);
        $this->get($review)->assertOk()->assertSee('wire:click="checkStatus"', false)->assertDontSee('wire:poll')->assertDontSee('wire:click="save"', false);
        $this->get($view)->assertOk()->assertSee('wire:click="checkStatus"', false)->assertDontSee('wire:poll');
        $this->assertSame($composition->id, Composition::forPatient($person)->sole()->id);
        $this->assertSame('saved-job', $composition->refresh()->latestSubmission->remoteJobId);
        $this->get($edit)->assertNotFound();
        $stale->call('save')->assertNotFound();
        $this->assertSame('08.09.2026', $composition->refresh()->eventPeriodEndDate);
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'POST'));
    }

    public function test_both_actions_require_an_explicit_notification_choice_before_writing(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        $wizard = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter['id']);
        $this->fakeEHealth([]);

        foreach (['save', 'create'] as $action) {
            $wizard->call($action)->assertHasErrors('form.informWithUuid')->assertHasNoErrors('form.guard');
        }

        $this->assertFalse(Composition::forPatient($person)->exists());
        Http::assertNothingSent();
        $wizard->call('skipAuthMethod')->call('save')->assertHasNoErrors()->assertRedirect();
    }

    public function test_missing_session_token_blocks_creation_but_allows_a_local_draft(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        $wizard = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod');
        session()->forget(config('ehealth.api.oauth.bearer_token'));
        $this->fakeEHealth([]);

        $wizard->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.submission_unavailable'));
        $this->assertFalse(Composition::forPatient($person)->exists());
        $wizard->call('save')->assertHasNoErrors()->assertRedirect();
        $this->assertNull(Composition::forPatient($person)->sole()->latestSubmission);
        Http::assertNothingSent();
    }

    public function test_a_stale_editor_cannot_overwrite_submit_or_delete_a_newer_draft(): void
    {
        $this->freezeTime();
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        $params = compact('legalEntity', 'person');
        Livewire::test(CompositionCreateTempDisability::class, $params)
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')->call('save')->assertRedirect();
        $draft = Composition::forPatient($person)->sole();
        $params['composition'] = $draft;
        $first = Livewire::test(CompositionCreateTempDisability::class, $params);
        $second = Livewire::test(CompositionCreateTempDisability::class, $params);
        $first->set('form.isAccident', true)->call('save')->assertHasNoErrors()->assertRedirect();
        $second->set('form.isIntoxicated', true)->call('save')->assertHasErrors('form.guard')
            ->assertSee(__('compositions.errors.draft_changed'))->call('create')->assertHasErrors('form.guard')
            ->assertSee(__('compositions.errors.draft_changed'))->call('delete')->assertNoRedirect();

        $this->assertTrue($draft->refresh()->isAccident);
        $this->assertFalse($draft->isIntoxicated);
        $this->assertNull($draft->latestSubmission);
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
    }

    public function test_discarding_an_unsaved_form_drops_the_encounter_link_without_persisting_anything(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        $params = compact('legalEntity', 'person');
        $wizard = Livewire::withQueryParams(['encounter' => $encounter['id']])->test(CompositionCreateTempDisability::class, $params)
            ->call('skipAuthMethod')->set('form.isAccident', true);
        $this->fakeEHealth([]);
        $wizard->call('discard')->assertRedirect(route('persons.compositions.temp-disability.create', $params));
        $this->assertFalse(Composition::forPatient($person)->exists());
        Http::assertNothingSent();
    }

    public function test_deleting_an_unsubmitted_draft_removes_its_clinical_rows_and_returns_to_a_clean_form(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        $params = compact('legalEntity', 'person');
        Livewire::test(CompositionCreateTempDisability::class, $params)
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')->call('save')->assertHasNoErrors();
        $draft = Composition::forPatient($person)->sole();
        $event = $draft->events->sole();
        $rows = [$draft, $draft->eventPeriod, $event, $event->code, $event->code->coding->sole(), $draft->categoryConcept, $draft->subject,
            $draft->subject->type->sole(), $draft->subject->type->sole()->coding->sole()];
        $editor = Livewire::test(CompositionCreateTempDisability::class, $params + ['composition' => $draft]);
        $this->fakeEHealth([]);
        $editor->assertSeeHtml('wire:click="delete"')->call('delete')
            ->assertRedirect(route('persons.compositions.temp-disability.create', $params));
        foreach ($rows as $row) {
            $this->assertModelMissing($row);
        }
        $this->assertModelExists($person);
        Http::assertNothingSent();
    }

    public function test_stale_editor_cannot_delete_a_draft_after_another_tab_submits_it(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        $params = compact('legalEntity', 'person');
        Livewire::test(CompositionCreateTempDisability::class, $params)
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')->call('save');
        $draft = Composition::forPatient($person)->sole();
        $editor = Livewire::test(CompositionCreateTempDisability::class, $params + ['composition' => $draft]);
        $link = $this->pendingOperation('other-tab', CompositionAction::CREATE, $person, $employee->uuid, $draft->encounterUuid, $draft->episodeOfCareUuid, $draft);
        $editor->call('delete')->assertNotFound();
        $this->assertModelExists($draft);
        $this->assertModelExists($link);
    }

    public function test_newborn_draft_uses_saved_values_from_either_card_and_rechecks_eligibility(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person] = $this->compositionFixture(
            ['composition:create', 'composition:search', 'patient_summary:read'],
            'ehealth',
        );
        $preperson = $this->compositionPreperson();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $method = (string) Str::uuid();
        $this->fakeEHealth([
            '*/encounters?*' => Http::response($this->eHealthBody([$encounter])),
            '*/encounters/*' => Http::response($this->eHealthBody($encounter)),
            '*/episodes/*' => Http::response($this->eHealthBody($this->episodeForEncounter($encounter, $legalEntity->uuid))),
            '*authentication_methods*' => Http::response($this->eHealthBody([['id' => $method, 'type' => 'OTP']])),
        ]);
        Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'person'))
            ->call('selectNewborn', $preperson->id)->call('selectEncounter', $encounter['id'])->call('selectAuthMethod', $method)
            ->set('form.newbornSex', 'FEMALE')->set('form.newbornBirthDate', '01.09.2026')->call('save')->assertHasNoErrors();
        $composition = Composition::forPatient($preperson)->sole();
        foreach (compact('person', 'preperson') as $key => $patient) {
            $params = compact('legalEntity', $key);
            $url = route($key . 's.compositions.edit', [$legalEntity, $patient, $composition]);
            $this->get($url)->assertOk()->assertSeeLivewire(CompositionCreateNewborn::class);
            Livewire::test(PatientCompositions::class, $params)->assertSee($url);
            $editor = Livewire::test(CompositionCreateNewborn::class, $params + compact('composition'))
                ->assertSet('form.newbornSex', 'FEMALE')->assertSet('form.newbornBirthDate', '01.09.2026')
                ->assertSet('form.informWithUuid', $method)->assertSet('form.sectionFocusUuid', $person->uuid)
                ->call('clearNewborn')->assertSet('form.subjectUuid', $preperson->uuid);
        }
        $other = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '2000-01-01', 'gender' => 'FEMALE']);
        $this->get(route('persons.compositions.edit', [$legalEntity, $other, $composition]))->assertNotFound();
        $this->get(route('prepersons.compositions.view', [$legalEntity, $this->compositionPreperson(), $composition]))->assertNotFound();
        $editor->set('form.newbornBirthDate', '02.09.2026')->call('save')->assertHasNoErrors();
        $this->assertSame('02.09.2026', $composition->refresh()->eventPeriodStartDate);
        $this->assertSame('02.09.2026', $composition->newbornBirthDate->format('d.m.Y'));
        $editor = Livewire::test(CompositionCreateNewborn::class, compact('legalEntity', 'person', 'composition'));
        $preperson->update(['status' => Status::INACTIVE]);
        $editor->call('save')->assertNotFound();
        Http::assertNotSent(fn($request) => $request->method() !== 'GET' || str_contains($request->url(), 'searchComposition'));
    }

    public function test_edit_rechecks_the_caregivers_method_and_replaces_the_focus_and_encounter_together(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $caregiver] = $this->compositionFixture(['composition:create', 'person:read']);
        $preperson = $this->compositionPreperson();
        $first = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $second = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $method = (string) Str::uuid();
        $this->fakeEHealth([
            '*/encounters?*' => Http::response($this->eHealthBody([$first])),
            "*/$caregiver->uuid/authentication_methods*" => Http::response($this->eHealthBody([['id' => $method, 'type' => 'OTP']])),
        ]);
        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'preperson'))
            ->call('selectEncounter', $first['id'])->set('form.category', 'CHILD_CARE')
            ->call('selectCaregiver', $caregiver->id)->call('selectAuthMethod', $method)->call('save')->assertHasNoErrors();
        $composition = Composition::forPatient($preperson)->sole();
        $this->assertSame($method, $composition->informWithUuid);
        $this->fakeEncounters([$first, $second]);
        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'preperson', 'composition'))
            ->assertSet('form.category', 'CHILD_CARE')->assertSet('caregiverFullName', $caregiver->fullName)
            ->assertSet('form.sectionFocusUuid', $caregiver->uuid)->assertSet('form.informWithUuid', null)
            ->assertSet('isReadyToSave', false)->assertHasErrors('form.informWithUuid')
            ->call('save')->assertHasErrors('form.informWithUuid')->assertSee(__('compositions.errors.auth_choice_required'))
            ->set('form.category', 'SICKNESS')->assertSet('caregiverFullName', '')
            ->call('selectEncounter', $second['id'])->call('skipAuthMethod')->call('acknowledgeUnidentifiedErln')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(CompositionCategory::SICKNESS, $composition->refresh()->category);
        $this->assertSame($preperson->uuid, $composition->sectionFocusUuid);
        $this->assertSame('preperson', $composition->sectionFocus->type->sole()->coding->sole()->code);
        $this->assertNull($composition->informWithUuid);
        $this->assertSame($second['id'], $composition->encounterUuid);
        $this->assertSame($second['episode']['identifier']['value'], $composition->episodeOfCareUuid);
        Http::assertNotSent(fn($request) => $request->method() !== 'GET');
    }

    public function test_list_actions_use_the_loaded_draft_and_submission_without_per_row_queries(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person, 'user' => $user] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')->call('save')->assertHasNoErrors();
        $link = $this->pendingOperation(
            'pending',
            CompositionAction::CREATE,
            $person,
            $employee->uuid,
            (string) Str::uuid(),
            (string) Str::uuid(),
            request: ['form' => ['subjectUuid' => $person->uuid, 'sectionFocusUuid' => $person->uuid]],
        );
        $rows = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->instance()->paginatedCompositions();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame($row->id === $link->linkableId, $row->fresh()->hasPendingSubmission);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            foreach ($rows as $row) {
                $pending = $row->id === $link->linkableId;
                $this->assertSame($pending, $row->hasPendingSubmission);
                $this->assertTrue($user->can('view', [$row, $person]));
                $this->assertSame(!$pending, $row->isEditable);
                $this->assertSame(!$pending, $user->can('update', [$row, $person]));
                $this->assertSame($pending, $user->can('reopenSubmission', [$row, $person]));
            }
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_list_restricts_submitted_and_legacy_drafts_to_the_current_author_and_entity(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person, 'user' => $user] = $this->compositionFixture();
        $other = $employee->replicate();
        $other->uuid = (string) Str::uuid();
        $other->save();
        $user->employees()->attach($other->id);
        $link = $this->pendingOperation('legacy', CompositionAction::CREATE, $person, $employee->uuid, (string) Str::uuid(), (string) Str::uuid());
        $record = $link->composition;
        $visible = fn() => Composition::visibleOnCard($person, $user)->whereKey($record)->exists();
        $this->assertTrue($visible());
        $legacy = $link->job->request_data;
        foreach ([
            ['userId' => $user->id],
            ['legalEntityId' => $legalEntity->id],
            ['userId' => null, 'legalEntityId' => null],
            ['userId' => $user->id + 1, 'legalEntityId' => $legalEntity->id],
            ['userId' => $user->id, 'legalEntityId' => $legalEntity->id + 1],
        ] as $owner) {
            $link->job->update(['request_data' => $legacy + $owner]);
            $this->assertFalse($visible());
            $this->assertFalse($user->can('viewSubmission', [Composition::class, $link]));
        }
        $link->job->update(['request_data' => $legacy + ['userId' => $user->id, 'legalEntityId' => $legalEntity->id]]);
        $this->assertTrue($visible());
        $record->author->update(['value' => $other->uuid]);
        $this->assertFalse($visible());
        $record->author->update(['value' => $employee->uuid]);
        foreach (['author', 'custodian'] as $name) {
            $identifier = $record->$name;
            $uuid = $identifier->value;
            $identifier->update(['value' => (string) Str::uuid()]);
            $this->assertFalse($visible());
            $identifier->update(['value' => $uuid]);
        }
        $record->update(['author_id' => null, 'custodian_id' => null, 'type_id' => null]);
        $link->job->update(['request_data' => $legacy]);
        $this->assertTrue($visible());
        $legacy['context']['author'] = (string) Str::uuid();
        $link->job->update(['request_data' => $legacy]);
        $this->assertFalse($visible());
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->assertDontSee($link->encounterUuid)->assertSet('hasPendingAsyncJobs', false);
    }

    public function test_edit_routes_and_writes_require_the_original_author_entity_and_an_unsubmitted_record(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person, 'user' => $user] = $this->compositionFixture(
            ['composition:create', 'composition:read', 'patient_summary:read'],
            'ehealth',
        );
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')->call('save')->assertHasNoErrors();
        $composition = Composition::forPatient($person)->sole();
        $params = compact('legalEntity', 'person', 'composition');
        $edit = route('persons.compositions.edit', $params);
        $this->get($edit . '?job=other-job')->assertNotFound();
        $this->get($edit . '?draft=' . Str::uuid())->assertNotFound();
        $stale = Livewire::test(CompositionCreateTempDisability::class, $params);
        $deleting = Livewire::test(CompositionCreateTempDisability::class, $params);
        $this->fakeEHealth([]);
        $user->revokePermissionTo('composition:create');
        $deleting->call('delete')->assertForbidden();
        $this->assertModelExists($composition);
        $user->givePermissionToParent('composition:create');
        foreach (['author', 'custodian'] as $name) {
            $identifier = $composition->$name;
            $uuid = $identifier->value;
            $identifier->update(['value' => (string) Str::uuid()]);
            $this->assertFalse(Composition::visibleOnCard($person, $user)->whereKey($composition)->exists());
            $this->get($edit)->assertNotFound();
            $this->get(route('persons.compositions.view', $params))->assertNotFound();
            $identifier->update(['value' => $uuid]);
        }

        $composition->update(['uuid' => (string) Str::uuid()]);
        $this->assertFalse($user->can('update', $composition));
        $this->assertFalse($user->can('view', $composition));
        foreach ([CompositionStatus::PRELIMINARY, CompositionStatus::FINAL] as $status) {
            $composition->update(['status' => $status]);
            $this->get($edit)->assertNotFound();
            $this->get(route('persons.compositions.view', $params))->assertOk()->assertDontSee(__('compositions.actions.edit_draft'));
        }
        $stale->call('create')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_unidentified_patient_warning_and_authorization_are_rechecked_after_reopening(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'user' => $user] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'preperson'))
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')->call('acknowledgeUnidentifiedErln')
            ->call('save')->assertHasNoErrors();
        $composition = Composition::forPatient($preperson)->sole();
        $this->fakeEncounters([$encounter]);
        $editor = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'preperson', 'composition'))
            ->assertSet('form.isUnidentified', true)->assertSet('form.sectionFocusUuid', $preperson->uuid)
            ->call('create')->assertHasErrors('form.acknowledgedUnidentifiedErln')
            ->call('acknowledgeUnidentifiedErln')->set('form.isAccident', true);
        $user->revokePermissionTo('composition:create');
        $editor->call('save')->assertForbidden();
        $this->assertFalse($composition->refresh()->isAccident);
        $this->assertNull($composition->latestSubmission);
    }

    public function test_an_uncertain_submission_locks_local_writes_even_if_the_encounter_is_changed(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee, 'person' => $person, 'user' => $user] = $this->compositionFixture();
        $first = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $other = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$first, $other]);
        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $first['id'])->call('skipAuthMethod')->call('save');
        $composition = Composition::forPatient($person)->sole();
        $params = compact('legalEntity', 'person', 'composition');
        $this->fakeEncounters([$first, $other]);
        $stale = Livewire::test(CompositionCreateTempDisability::class, $params)
            ->assertSet('form.encounterUuid', $first['id'])
            ->call('selectEncounter', $other['id'])->call('skipAuthMethod')->assertSet('form.encounterUuid', $other['id']);
        $this->fakeEncounters([$first]);
        $editor = Livewire::test(CompositionCreateTempDisability::class, $params)->assertSet('form.encounterUuid', $first['id']);
        $this->fakeEHealth($this->encounterRoutes([$first]) + ['*/composition' => Http::response([], 502)]);
        $this->followCompositionRedirect($editor->call('create'))->assertSee(__('compositions.errors.submission_unconfirmed'));
        $this->assertFalse($user->can('update', $composition->fresh()));
        $stale->call('save')->assertNotFound();
        $this->assertSame($first['id'], $composition->refresh()->encounterUuid);
        $this->assertNull($composition->latestSubmission->remoteJobId);
        $employee->update(['is_active' => false]);
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->assertDontSee($first['id'])->assertDontSee(__('compositions.errors.submission_unconfirmed'))
            ->call('recoverSubmission', $composition->latestSubmission->id)->assertNotFound();
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'POST'));
    }
}
