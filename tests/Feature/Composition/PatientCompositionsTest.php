<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Livewire\Person\Records\PatientCompositions;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The list side of TV 3.8: cancellation, ERLN retry and the async jobs both of them
 * schedule.
 *
 * eHealth answers cancelComposition and the ERLN resend with a job, not with a result,
 * so the conclusion is unchanged until that job reports DONE. These tests pin that the
 * local projection follows the job rather than the request.
 */
class PatientCompositionsTest extends TestCase
{
    use CompositionTestFixtures;
    use RefreshCompositionDatabase;

    /**
     * TV 3.8.2.15.4 — cancelling records the job and leaves the conclusion FINAL.
     */
    public function test_cancelling_records_the_job_and_does_not_change_the_status_yet(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture(
            scopes: ['composition:read', 'composition:search', 'composition:cancel'],
        );

        $this->fakeSignatureService('signed-cancellation');
        $composition = $this->storedComposition($person, $employee->uuid);
        $this->fakeEHealth([
            '*/encounters/*' => Http::response($this->eHealthBody($this->compositionEncounter($composition->encounterUuid, $employee->uuid, $composition->episodeOfCareUuid))),
            '*/integrationData' => Http::response([['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'DONE']]),
            '*/composition/*' => Http::response(['data' => ['id' => 'job-cancel', 'status' => 'PENDING']], 200),
            '*' => Http::response($this->eHealthBody([]), 200),
        ]);

        $component = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('openCancellationModal', $composition->uuid)
            ->assertSet('showSignatureModal', true)
            ->set('form.reason', $this->firstCancellationReason())
            ->set('form.reasonText', 'Помилково створений висновок')
            ->set('form.knedp', 'ca-1')
            ->call('cancelComposition', base64_encode('key-container'), 'secret');

        $component->assertSet('showSignatureModal', false);

        Http::assertSent(static fn($request): bool => $request->data() === ['data' => 'signed-cancellation']);

        $composition->refresh();

        $this->assertSame('job-cancel', $composition->latestSubmission->remoteJobId);
        $this->assertSame(CompositionAction::CANCEL, $composition->latestSubmission->action);
        $this->assertSame(
            CompositionStatus::FINAL,
            $composition->status,
            'The conclusion stays final until eHealth reports the cancellation done.',
        );
    }

    public function test_cancellation_rechecks_the_performer_running_task_and_every_signed_successor_link(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture(
            scopes: ['composition:read', 'composition:search', 'composition:cancel'],
        );
        $record = $this->storedComposition($person, $employee->uuid);
        $this->fakeEHealth([
            '*/encounters/*' => Http::sequence()
                ->push($this->eHealthBody($this->compositionEncounter($record->encounterUuid, (string) Str::uuid(), $record->episodeOfCareUuid)))
                ->push($this->eHealthBody($this->compositionEncounter($record->encounterUuid, $employee->uuid, $record->episodeOfCareUuid))),
            '*/integrationData' => Http::response([[
                'component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'ERROR', 'taskStatus' => 'PENDING',
            ]]),
        ]);
        $list = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('openCancellationModal', $record->uuid)->assertSet('showSignatureModal', false)->assertSee(__('compositions.errors.cancel_not_author'))
            ->call('openCancellationModal', $record->uuid)->assertSet('showSignatureModal', false)->assertSee(__('compositions.errors.cancel_erln_pending'));
        $successor = $this->storedComposition($person, $employee->uuid);
        $successor->relatedIdentifiers()->create(['value' => (string) Str::uuid()], ['code' => 'replaces', 'position' => 0]);
        $successor->relatedIdentifiers()->create(['value' => $record->uuid], ['code' => 'transforms', 'position' => 1]);
        $list->call('openCancellationModal', $record->uuid)->assertSet('showSignatureModal', false)->assertSee(__('compositions.errors.cancel_successor'));
        Http::assertSentCount(3);
        $this->assertFalse($record->ehealthLinks()->exists());
    }

    public function test_newborn_cancellation_requires_an_empty_integration_list(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture(
            scopes: ['composition:read', 'composition:search', 'composition:cancel'],
        );
        $record = $this->storedComposition($person, $employee->uuid, ['type' => CompositionType::NEWBORN->value]);
        $this->fakeEHealth([
            '*/encounters/*' => Http::response($this->eHealthBody($this->compositionEncounter($record->encounterUuid, $employee->uuid, $record->episodeOfCareUuid))),
            '*/integrationData' => Http::sequence()
                ->push(['data' => []])
                ->push([['component' => 'DRACS', 'type' => 'CHECK_DRACS', 'taskStatus' => 'PENDING']]),
        ]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('openCancellationModal', $record->uuid)->assertSet('showSignatureModal', true)
            ->call('openCancellationModal', $record->uuid)->assertSet('showSignatureModal', false)
            ->assertSee(__('compositions.errors.cancel_has_integration'));
    }

    // TV 3.8.2.15.4: only a DONE job turns the conclusion into an erroneous entry.
    public function test_polling_moves_a_cancelled_conclusion_only_once_the_job_is_done(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture(
            scopes: ['composition:read', 'composition:search', 'composition:cancel'],
        );

        $composition = $this->storedComposition($person, $employee->uuid, [
            'job_id' => 'job-cancel',
            'operation' => CompositionAction::CANCEL->value,
        ]);

        $this->fakeEHealth(['*' => Http::response(['data' => ['status' => 'PENDING']], 200)]);

        $job = $this->compositionJob('job-cancel');
        $job->handle();
        $job->assertReleased();

        $component = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->assertSee(__('compositions.async.pending'))
            ->assertDontSeeHtml('wire:click="openCancellationModal(')
            ->assertDontSeeHtml('wire:click="loadPrintForm(')
            ->call('openCancellationModal', $composition->uuid)->assertSet('showSignatureModal', false);

        $this->assertSame(CompositionStatus::FINAL, $composition->fresh()->status);
        $this->assertFalse($composition->fresh()->isCancellable);

        $this->fakeEHealth([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*' => Http::response(['data' => array_replace($composition->toDetail(), ['status' => 'ENTERED_IN_ERROR'])]),
        ]);
        $this->compositionJob('job-cancel')->handle();

        $component->call('$refresh')->assertDontSee(__('compositions.async.pending'))->assertSee(__('compositions.messages.cancelled'));

        $this->assertSame(CompositionStatus::ENTERED_IN_ERROR, $composition->fresh()->status);
        $this->assertSame('ENTERED_IN_ERROR', $composition->fresh()->toDetail()['status']);
    }

    public function test_a_failed_job_is_reported_and_changes_nothing(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture(
            scopes: ['composition:read', 'composition:search', 'composition:cancel'],
        );

        $composition = $this->storedComposition($person, $employee->uuid, [
            'job_id' => 'job-cancel',
            'operation' => CompositionAction::CANCEL->value,
        ]);

        $this->fakeEHealth([
            '*' => Http::response([
                'data' => [
                    'status' => 'FAILED',
                    'response_data' => ['error' => ['message' => 'Термін скасування минув']],
                ],
            ], 200),
        ]);

        $this->compositionJob('job-cancel')->handle();
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->assertSee('Термін скасування минув');

        $composition->refresh();

        $this->assertSame(CompositionStatus::FINAL, $composition->status);
        $this->assertSame('FAILED', $composition->latestSubmission->resultStatus);
        $this->assertSame('Термін скасування минув', $composition->latestSubmission->errorMessage);
    }

    public function test_a_rejection_without_error_details_is_still_visible_in_the_list(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $this->storedComposition($person, $employee->uuid, ['job_id' => 'job-cancel', 'operation' => CompositionAction::CANCEL->value]);
        $this->fakeEHealth(['*/composition/job/job-cancel' => Http::response(['status' => 'FAILED'])]);
        $this->compositionJob('job-cancel')->handle();

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->assertSee(__('compositions.errors.async_job_failed'))->assertSet('hasPendingAsyncJobs', false);
    }

    /**
     * TV 3.8.2.14 — the ERLN retry is asynchronous as well, so it is recorded the same way.
     */
    public function test_the_erln_retry_records_its_own_job(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture(
            scopes: ['composition:read', 'composition:search', 'composition:create'],
        );

        $composition = $this->storedComposition($person, $employee->uuid, ['erln_status' => 'ERROR']);

        $this->fakeEHealth([
            '*/integrationData' => Http::response([['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'ERROR', 'statusMessage' => 'Registry error']]),
            '*' => Http::response(['data' => ['id' => 'job-erln', 'status' => 'PENDING']], 200),
        ]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('openErlnResendModal', $composition->uuid)
            ->assertSet('showErlnResendModal', true)
            ->call('resendErln')
            ->assertSet('showErlnResendModal', false);

        $composition->refresh();

        $this->assertSame('job-erln', $composition->latestSubmission->remoteJobId);
        $this->assertSame(CompositionAction::ERLN_RETRY, $composition->latestSubmission->action);
    }

    public function test_an_older_registry_response_cannot_authorize_a_retry(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $record = $this->storedComposition($person, $employee->uuid, ['erln_status' => 'ERROR']);
        $record->erln->update(['ehealth_updated_at' => now()]);
        $this->fakeEHealth(['*/integrationData' => Http::response([[
            'component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'ERROR',
            'statusMessage' => 'Earlier error', 'updatedAt' => now()->subMinute()->toIso8601String(),
        ]])]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('openErlnResendModal', $record->uuid)->call('resendErln')->assertSee(__('compositions.errors.integration_stale'));
        Http::assertSentCount(1);
        $this->assertFalse($record->ehealthLinks()->exists());
        $this->assertSame('Registry error', $record->fresh()->erln->statusMessage);
    }

    public function test_retry_stops_if_the_registry_has_already_accepted_the_record(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $record = $this->storedComposition($person, $employee->uuid, ['erln_status' => 'ERROR']);
        $this->fakeEHealth(['*/integrationData' => Http::response([[
            'component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'DONE', 'statusCode' => 1101,
            'details' => ['SL_NUM' => '00123', 'IC_NUM' => 123],
        ]])]);
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))->call('openErlnResendModal', $record->uuid)
            ->call('resendErln')->assertSee('00123')->assertDontSeeHtml('wire:click="openErlnResendModal(');
        Http::assertSentCount(1);
        $this->assertFalse($record->ehealthLinks()->exists());
        $this->assertSame('1101', $record->refresh()->erln->statusCode);
        $this->assertSame(123, $record->erln->details['IC_NUM']);
    }

    // TV 3.8.1.9 / 3.8.2.11: search imports remote pages before the list paginates locally.
    public function test_searching_is_authorised_and_pages_the_remote_result_set(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture(
            scopes: ['composition:read', 'composition:search'],
        );

        $remoteUuid = (string) Str::uuid();

        $this->fakeEHealth([
            '*' => Http::response($this->eHealthBody([[
                'identifier' => ['value' => $remoteUuid],
                'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => CompositionType::TEMP_DISABILITY->value]]],
                'status' => 'FINAL',
                'title' => 'МВТН',
                'subject' => [
                    'value' => $person->uuid,
                    'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'person']]],
                ],
            ]]), 200),
        ]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('search')
            ->assertOk();

        Http::assertSent(static fn($request): bool => str_contains($request->url(), 'limit='));

        $this->assertNotNull(
            Composition::whereUuid($remoteUuid)->first(),
            'A searched conclusion is mirrored locally so the list has one record shape.',
        );
    }

    /**
     * A user without the search scope cannot pull conclusions in through the list either.
     */
    public function test_searching_without_the_scope_is_refused(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture(
            scopes: ['composition:read'],
        );

        $this->fakeEHealth(['*' => Http::response($this->eHealthBody([]), 200)]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('search')
            ->assertNotFound();
    }

    public function test_detail_view_reads_the_local_record_without_remote_context(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $composition = $this->storedComposition($person, $employee->uuid, [
            'episode_of_care_id' => null,
            'title' => 'Local conclusion',
        ]);
        $this->fakeEHealth(['*' => Http::response(['data' => []])]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('viewComposition', $composition->uuid)
            ->assertSet('showDetailModal', true)
            ->assertSet('viewingComposition.title', 'Local conclusion');

        Http::assertNothingSent();
    }

    public function test_a_patient_card_cannot_open_another_patients_conclusion(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $anotherPerson = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '2000-01-01', 'gender' => 'MALE']);
        $composition = $this->storedComposition($anotherPerson, $employee->uuid);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('viewComposition', $composition->uuid)
            ->assertNotFound();
    }

    public function test_a_late_worker_keeps_a_newer_registry_snapshot_and_polls_again(): void
    {
        ['employee' => $employee, 'person' => $person] = $this->compositionFixture();
        $record = $this->storedComposition($person, $employee->uuid, [
            'job_id' => 'late-erln', 'operation' => CompositionAction::ERLN_RETRY->value, 'erln_status' => 'ERROR',
        ]);
        $newer = now()->addMinutes(2);
        $record->erln->update(['integration_status' => 'SUCCESS', 'record_number' => '12345', 'ehealth_updated_at' => $newer]);
        $item = ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD'];
        $this->fakeEHealth([
            '*/composition/job/*' => Http::response(['status' => 'DONE']),
            '*integrationData*' => Http::sequence()
                ->push([$item + ['integrationStatus' => 'ERROR', 'updatedAt' => now()->addMinute()->toISOString()]])
                ->push([$item + ['integrationStatus' => 'SUCCESS', 'updatedAt' => $newer->toISOString(), 'details' => ['SL_NUM' => '12345']]]),
            '*' => Http::response(['data' => $record->toDetail()]),
        ]);

        $worker = $this->compositionJob('late-erln');
        $worker->handle();
        $worker->assertReleased();
        $this->assertSame('PENDING', $record->refresh()->latestSubmission->resultStatus);
        $this->assertSame('12345', $record->erln->recordNumber);

        $this->compositionJob('late-erln')->handle();
        $this->assertSame('DONE', $record->refresh()->latestSubmission->resultStatus);
        $this->assertSame('12345', $record->erln->recordNumber);
    }

    public function test_erln_refresh_failure_keeps_the_completed_job_available_for_retry(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $composition = $this->storedComposition($person, $employee->uuid, [
            'job_id' => 'job-erln',
            'operation' => CompositionAction::ERLN_RETRY->value,
            'erln_status' => 'ERROR',
        ]);
        $composition->erln->update(['ehealth_updated_at' => now()->subHour()]);
        $this->fakeEHealth([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*integrationData*' => Http::response([], 500),
            '*' => Http::response(['data' => $composition->toDetail()]),
        ]);
        $component = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'));
        try {
            $this->compositionJob('job-erln')->handle();
            $this->fail('Unavailable integration data must trigger a queue retry.');
        } catch (EHealthResponseException $exception) {
            $this->assertSame(500, $exception->getCode());
        }
        $component->call('$refresh');
        $this->assertSame('PENDING', $composition->fresh()->latestSubmission->resultStatus);

        $this->fakeEHealth([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*integrationData*' => Http::response(['data' => [[
                'component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'SUCCESS',
                'details' => ['SL_NUM' => '12345'],
            ]]]),
            '*' => Http::response(['data' => $composition->toDetail()]),
        ]);
        $this->compositionJob('job-erln')->handle();
        $component->call('$refresh');
        $this->assertSame('DONE', $composition->fresh()->latestSubmission->resultStatus);
        $this->assertSame('SUCCESS', $composition->fresh()->erln->integrationStatus);
        $this->assertSame('12345', $composition->fresh()->erln->recordNumber);
    }

    public function test_sync_rejects_a_search_result_without_a_document_identifier(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $this->fakeEHealth(['*searchComposition*' => Http::response([[
            'status' => 'FINAL', 'subject' => ['value' => $person->uuid],
        ]])]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('sync')->assertSee(__('compositions.errors.invalid_response'))
            ->assertDontSee(__('compositions.messages.sync_success'));

        $this->assertFalse(Composition::forPatient($person)->exists());
        Http::assertSentCount(1);
    }

    public function test_search_synchronizes_all_pages_and_rendering_does_not_repeat_requests(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        config(['ehealth.api.page_size' => 1]);
        $ids = [(string) Str::uuid(), (string) Str::uuid()];
        $this->fakeEHealth(['*searchComposition*' => static function ($request) use ($ids, $person) {
            $offset = (int) ($request['offset'] ?? 0);

            return Http::response(['data' => isset($ids[$offset]) ? [[
                'identifier' => ['value' => $ids[$offset]],
                'status' => 'FINAL',
                'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => 'TEMP_DISABILITY']]],
                'subject' => ['value' => $person->uuid],
            ]] : []]);
        }]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('search')->call('$refresh');

        $this->assertSame(2, Composition::forPatient($person)->count());
        $this->assertCount(3, Http::recorded());
    }

    public function test_focus_search_displays_unknown_subjects_without_assigning_them_to_the_card_and_stops_at_a_repeated_page(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        config(['ehealth.api.page_size' => 5]);
        $uuid = (string) Str::uuid();
        $page = [
            ['identifier' => ['value' => (string) Str::uuid()], 'status' => 'FINAL'],
            ['identifier' => ['value' => $uuid], 'status' => 'FINAL', 'subject' => ['value' => $person->uuid]],
        ];
        foreach (['NEWBORN', 'NEWBORN', 'TEMP_DISABILITY'] as $type) {
            $page[] = [
                'identifier' => ['value' => (string) Str::uuid()], 'status' => 'FINAL', 'subject' => ['value' => (string) Str::uuid()],
                'section' => ['focus' => ['value' => $person->uuid]], 'type' => ['coding' => [['code' => $type]]],
            ];
        }
        $this->fakeEHealth(['*searchComposition*' => Http::sequence()->push($page)->push($page)]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->set('filterSectionFocusUuid', $person->uuid)->call('search')->assertHasNoErrors()->assertSee($page[0]['identifier']['value'])
            ->assertCount('focusSummaries', 4)->assertSee($page[2]['subject']['value'])->assertSee($page[3]['subject']['value'])
            ->assertSee($page[4]['subject']['value'])->call('resetFilters')->assertSet('focusSummaries', []);

        $this->assertSame($uuid, Composition::forPatient($person)->sole()->uuid);
        Http::assertSent(fn($request) => $request['focus'] === $person->uuid && !isset($request['subject']));
        Http::assertSentCount(2);
    }

    public function test_the_list_shows_a_creation_completed_by_the_worker_after_the_wizard_has_closed(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $encounterUuid = (string) Str::uuid();
        $episodeUuid = (string) Str::uuid();
        $compositionUuid = (string) Str::uuid();
        $operation = $this->pendingOperation('closed-wizard-job', CompositionAction::CREATE, $person, $employee->uuid, $encounterUuid, $episodeUuid);
        $this->fakeEHealth([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE',
                'links' => [['href' => "/composition/$compositionUuid"]]]]),
            '*' => Http::response(['data' => [
                'identifier' => ['value' => $compositionUuid], 'status' => 'PRELIMINARY', 'title' => 'Created remotely',
                'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => 'TEMP_DISABILITY']]],
                'author' => ['value' => $employee->uuid], 'encounter' => ['value' => $encounterUuid],
                'subject' => ['value' => $person->uuid],
            ]]),
        ]);
        $component = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'));
        $component->assertSet('hasPendingAsyncJobs', true)->assertSeeHtml('wire:click="$refresh"')->assertDontSeeHtml('wire:poll');
        $this->compositionJob('closed-wizard-job')->handle();
        $component->call('$refresh')->assertSet('hasPendingAsyncJobs', false)->assertDontSeeHtml('wire:click="$refresh"')->assertSee('Created remotely');
        $composition = Composition::whereUuid($compositionUuid)->firstOrFail();
        $this->assertSame($person->id, $composition->personId);
        $this->assertSame($episodeUuid, $composition->episodeOfCareUuid);
        $this->assertSame('DONE', $operation->fresh()->resultStatus);
        $this->assertSame($composition->id, $operation->fresh()->linkableId);
    }

    private function storedComposition(Person $person, string $authorUuid, array $overrides = []): Composition
    {
        $jobId = $overrides['job_id'] ?? null;
        $operation = $overrides['operation'] ?? null;
        $erlnStatus = $overrides['erln_status'] ?? null;
        unset($overrides['job_id'], $overrides['operation'], $overrides['erln_status']);
        $type = CompositionType::from($overrides['type'] ?? CompositionType::TEMP_DISABILITY->value);
        unset($overrides['type'], $overrides['author_uuid'], $overrides['subject_uuid'], $overrides['encounter_uuid'], $overrides['episode_of_care_uuid'], $overrides['event_period_start'], $overrides['event_period_end'], $overrides['category']);

        $typeConcept = \App\Models\MedicalEvents\Sql\CodeableConcept::create(['text' => null]);
        $typeConcept->coding()->create([
            'system' => 'COMPOSITION_TYPES',
            'code' => $type->value,
        ]);

        $categoryConcept = \App\Models\MedicalEvents\Sql\CodeableConcept::create(['text' => null]);
        $categoryConcept->coding()->create([
            'system' => 'COMPOSITION_CATEGORIES',
            'code' => CompositionCategory::SICKNESS->value,
        ]);

        $author = \App\Models\MedicalEvents\Sql\Identifier::create(['value' => $authorUuid]);
        $subject = \App\Models\MedicalEvents\Sql\Identifier::create(['value' => $person->uuid]);
        $encounter = \App\Models\MedicalEvents\Sql\Identifier::create(['value' => (string) Str::uuid()]);
        $episode = \App\Models\MedicalEvents\Sql\Identifier::create(['value' => (string) Str::uuid()]);

        $composition = Composition::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'person_id' => $person->id,
            'status' => CompositionStatus::FINAL->value,
            'title' => 'МВТН',
            'type_id' => $typeConcept->id,
            'category_id' => $categoryConcept->id,
            'author_id' => $author->id,
            'subject_id' => $subject->id,
            'encounter_id' => $encounter->id,
            'episode_of_care_id' => $episode->id,
            'date' => now()->utc(),
        ], $overrides));

        $composition->events()->create(['position' => 0])->period()->create([
            'start' => '2026-09-01',
            'end' => '2026-09-05',
        ]);

        if ($erlnStatus !== null) {
            $composition->update(['section_focus_id' => \App\Repositories\MedicalEvents\Repository::identifier()->store(
                \App\Dto\Reference\Model::patient($person->uuid, false)->identifier,
            )->id]);
            $composition->integrations()->create([
                'component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integration_status' => $erlnStatus,
                'status_message' => 'Registry error',
            ]);
        }
        if ($jobId !== null) {
            $this->pendingOperation($jobId, CompositionAction::from($operation), $person, $authorUuid, $encounter->value, $episode->value, $composition);
        }

        return $composition->refresh();
    }

    private function firstCancellationReason(): string
    {
        return (string) array_key_first(
            dictionary()->basics()
                ->byName(CompositionType::TEMP_DISABILITY->cancellationReasonDictionary())
                ->asCodeDescription()
                ->all(),
        );
    }
}
