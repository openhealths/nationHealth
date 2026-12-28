<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Classes\eHealth\Api\Responses\Collections\CompositionDetails;
use App\Classes\eHealth\EHealth;
use App\Dto\Composition\Model as CompositionData;
use App\Dto\Composition\SubmissionSnapshot;
use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionStatus;
use App\Enums\JobStatus;
use App\Enums\Preperson\Status as PrepersonStatus;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Exceptions\MedicalEvents\CompositionSubmissionException;
use App\Jobs\ProcessComposition;
use App\Models\EhealthJob;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\CompositionLink;
use App\Models\Person\Person;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CompositionSubmissionTest extends TestCase
{
    use CompositionTestFixtures;
    use RefreshCompositionDatabase;
    use StoresCompositionDocuments;

    public function test_creation_job_promotes_its_local_draft_only_after_storage(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $uuid = (string) Str::uuid();
        $encounter = (string) Str::uuid();
        $this->fakeEHealth([
            '*/composition' => Http::response(['id' => 'create-job', 'status' => 'DONE']),
            '*/composition/job/create-job' => Http::response(['status' => 'DONE', 'links' => [['href' => "/composition/$uuid"]]]),
            "*/composition/$uuid/episode/*" => Http::response([
                'identifier' => ['value' => $uuid], 'status' => 'PRELIMINARY',
                'type' => ['coding' => [['code' => 'TEMP_DISABILITY', 'system' => 'COMPOSITION_TYPES']]],
                'subject' => ['value' => $person->uuid], 'author' => ['value' => $employee->uuid],
                'encounter' => ['value' => $encounter],
            ]),
        ]);
        $repository = Repository::composition();
        $operation = $repository->beginCreation(
            $this->draftData($person, $employee->uuid, $encounter, (string) Str::uuid()),
            $person,
            auth()->user(),
            legalEntity()->id,
            new SubmissionSnapshot([], []),
        );
        ProcessComposition::track($operation, EHealth::composition()->create([])->validate());
        $draft = $operation->linkable;
        $hint = $draft->relatedIdentifiers()->create(['value' => (string) Str::uuid()], ['code' => 'appends', 'position' => 0]);
        $this->assertNull($draft->uuid);
        $this->assertSame(CompositionStatus::DRAFT, $draft->status);
        $this->assertFalse($draft->hasReadContext);
        $this->assertSame($encounter, $draft->encounterUuid);
        $this->assertSame('PENDING', $operation->resultStatus, 'Remote completion must not skip local storage.');
        $this->assertSame(1, CompositionLink::forPatient($person)->pending()->count());
        $latePoll = $operation->fresh('job');
        $worker = $this->compositionJob('create-job');
        $worker->handle();
        $worker->assertNotReleased();

        // A duplicate delivery skips the request. A rejection already in flight must also leave the result intact.
        $duplicate = $this->compositionJob('create-job');
        $duplicate->handle();
        $duplicate->assertNotReleased();
        $repository->failSubmission($latePoll, ['Rejected']);
        $this->assertSame(['status' => 'DONE', 'compositionUuid' => $uuid, 'errors' => []], $operation->fresh()->job->response_data);
        $composition = Repository::composition()->findForPatientByUuid($person, $uuid);
        $this->assertSame($draft->id, $composition->id);
        $this->assertCount(0, $composition->relatedIdentifiers);
        $this->assertModelMissing($hint);
        $this->assertSame(JobStatus::COMPLETED->value, $operation->fresh()->status);
        $this->assertSame('DONE', $operation->fresh()->resultStatus);
        $this->assertSame(0, CompositionLink::forPatient($person)->pending()->count());
        Http::assertSentCount(3);
    }

    public function test_missing_token_after_submission_preserves_the_receipt_for_recovery(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $operation = Repository::composition()->beginCreation(
            $this->draftData($person, $employee->uuid, (string) Str::uuid(), (string) Str::uuid()),
            $person,
            auth()->user(),
            legalEntity()->id,
            new SubmissionSnapshot([], []),
        );
        $tokenKey = config('ehealth.api.oauth.bearer_token');
        session()->forget($tokenKey);

        try {
            ProcessComposition::track($operation, ['id' => 'accepted-job', 'status' => 'PENDING']);
            $this->fail('Polling must stop when the session token is missing.');
        } catch (CompositionSubmissionException $exception) {
            $this->assertSame(__('compositions.errors.polling_suspended'), $exception->getMessage());
            $this->assertSame('accepted-job', $exception->remoteJobId);
            $this->assertInstanceOf(CompositionSubmissionException::class, $exception->getPrevious());
            $this->assertSame(__('compositions.errors.submission_unavailable'), $exception->getPrevious()->getMessage());
        }

        Bus::assertNothingBatched();
        $this->assertSame(JobStatus::SUSPENDED->value, $operation->fresh()->job->status);
        session()->put($tokenKey, 'renewed-test-token');
        ProcessComposition::resumePolling($person, $operation->id);
        Bus::assertBatchCount(1);
        $this->assertSame('accepted-job', CompositionLink::forPatient($person)->pending()->sole()->remoteJobId);
        Http::assertNothingSent();
    }

    public function test_receipt_arriving_after_recovery_does_not_restart_polling(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $this->fakeEHealth(['*/composition' => Http::response(['id' => 'late-receipt', 'status' => 'PENDING'])]);
        $document = $this->draftData($person, $employee->uuid, (string) Str::uuid(), (string) Str::uuid());
        $link = Repository::composition()->beginCreation(
            $document,
            $person,
            auth()->user(),
            legalEntity()->id,
            new SubmissionSnapshot([], []),
        );
        $pending = CompositionLink::forPatient($person)->pending()->sole();
        $pending->job->update(['status' => JobStatus::COMPLETED->value, 'response_data' => ['status' => 'DONE']]);
        $pending->update(['status' => JobStatus::COMPLETED->value]);
        ProcessComposition::track($link, EHealth::composition()->create([])->validate());

        $this->assertSame('late-receipt', $link->remoteJobId);
        $this->assertSame(JobStatus::COMPLETED->value, $link->fresh()->status);
        $this->assertSame('DONE', $link->fresh()->job->response_data['status']);
        Bus::assertNothingBatched();
    }

    public function test_sync_before_polling_preserves_the_draft_id_and_imported_details(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $encounter = (string) Str::uuid();
        $episode = (string) Str::uuid();
        $link = $this->pendingOperation('sync-job', CompositionAction::CREATE, $person, $employee->uuid, $encounter, $episode);
        $draftAuthor = $link->composition->author;
        $draftType = $link->composition->typeConcept;
        $hint = $link->composition->relatedIdentifiers()->create(['value' => (string) Str::uuid()], ['code' => 'appends', 'position' => 0]);
        $uuid = (string) Str::uuid();
        $document = [
            'identifier' => ['value' => $uuid], 'status' => 'PRELIMINARY',
            'type' => ['coding' => [['code' => 'TEMP_DISABILITY', 'system' => 'COMPOSITION_TYPES']]],
            'subject' => ['value' => $person->uuid], 'author' => ['value' => $employee->uuid],
            'encounter' => ['value' => $encounter],
        ];
        $imported = $this->storeDocument($document + [
            'title' => 'Imported title', 'event' => [['period' => ['start' => '2026-09-01T00:00:01Z']]],
            'relatesTo' => [['code' => 'transforms', 'targetIdentifier' => ['value' => (string) Str::uuid()]]],
        ], $person, $episode);
        $target = $imported->relatedIdentifiers->sole();
        $period = $imported->eventPeriod;
        $this->storeIntegrations($imported, [
            ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'SUCCESS'],
        ]);
        $this->assertNotSame($link->linkableId, $imported->id);
        $this->fakeEHealth([
            '*/composition/job/sync-job' => Http::response(['status' => 'DONE', 'links' => [['href' => "/composition/$uuid"]]]),
            "*/composition/$uuid/episode/*" => Http::response($document),
        ]);
        $worker = $this->compositionJob('sync-job');
        $wasStrict = Model::preventsSilentlyDiscardingAttributes();
        Model::preventSilentlyDiscardingAttributes();
        try {
            $worker->handle();
        } finally {
            Model::preventSilentlyDiscardingAttributes($wasStrict);
        }
        $worker->assertNotReleased();
        $record = Composition::forPatient($person)->sole();
        $this->assertSame($link->linkableId, $record->id);
        $this->assertSame($link->composition->draftRevision, $record->draftRevision);
        $this->assertSame('Imported title', $record->title);
        $this->assertSame($imported->authorId, $record->authorId);
        $this->assertModelMissing($draftAuthor);
        $this->assertModelMissing($draftType);
        $this->assertModelMissing($hint);
        $this->assertSame($target->id, $record->relatedIdentifiers->sole()->id);
        $this->assertSame('transforms', $record->relatedIdentifiers->sole()->pivot->code);
        $this->assertSame('SUCCESS', $record->erln->integrationStatus);
        $this->assertSame('01.09.2026', $record->eventPeriodStartDate);
        $this->assertTrue($period->is($record->events->sole()->period));
        $this->assertSame($uuid, $record->uuid);
    }

    public function test_a_late_result_cannot_promote_a_failed_creation_even_without_a_loaded_job(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $encounter = (string) Str::uuid();
        $episode = (string) Str::uuid();
        $link = $this->pendingOperation('late', CompositionAction::CREATE, $person, $employee->uuid, $encounter, $episode);
        $late = $link->fresh();
        $document = new CompositionDetails([
            'identifier' => ['value' => (string) Str::uuid()], 'status' => 'PRELIMINARY',
            'type' => ['coding' => [['code' => 'TEMP_DISABILITY', 'system' => 'COMPOSITION_TYPES']]],
            'subject' => ['value' => $person->uuid], 'author' => ['value' => $employee->uuid],
            'encounter' => ['value' => $encounter],
        ]);
        $data = objectMapper()->map($document, new CompositionData($person, $episode));
        $repository = Repository::composition();
        $repository->failSubmission($link, ['Rejected']);

        $this->assertFalse($repository->finishSubmission($late, $person, $data, ['status' => 'DONE']));
        $this->assertSame(JobStatus::FAILED->value, $link->refresh()->status);
        $this->assertSame(['Rejected'], $link->job->response_data['errors']);
        $this->assertNull($link->composition->uuid);
        $this->assertTrue($link->composition->isEditable);
    }

    public function test_polling_cannot_replace_a_synchronized_document_from_another_encounter(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $encounter = (string) Str::uuid();
        $episode = (string) Str::uuid();
        $link = $this->pendingOperation('conflict', CompositionAction::CREATE, $person, $employee->uuid, $encounter, $episode);
        $uuid = (string) Str::uuid();
        $document = [
            'identifier' => ['value' => $uuid], 'status' => 'PRELIMINARY',
            'type' => ['coding' => [['code' => 'TEMP_DISABILITY', 'system' => 'COMPOSITION_TYPES']]],
            'subject' => ['value' => $person->uuid], 'author' => ['value' => $employee->uuid],
        ];
        $other = (string) Str::uuid();
        $imported = $this->storeDocument($document + ['encounter' => ['value' => $other]], $person, $episode);
        $this->fakeEHealth([
            '*/composition/job/conflict' => Http::response(['status' => 'DONE', 'links' => [['href' => "/composition/$uuid"]]]),
            "*/composition/$uuid/episode/*" => Http::response($document + ['encounter' => ['value' => $encounter]]),
        ]);
        try {
            $this->compositionJob('conflict')->handle();
            $this->fail('A conflicting import must not be merged into the draft.');
        } catch (CompositionGuardException) {
            $this->assertSame($other, $imported->fresh()->encounterUuid);
            $this->assertSame('PENDING', $link->fresh()->resultStatus);
            $this->assertNull($link->fresh()->composition->uuid);
        }
    }

    public function test_retry_keeps_the_failed_operation_and_isolated_patient_ownership(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $otherPerson = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '2000-01-01', 'gender' => 'MALE']);
        $preperson = $this->compositionPreperson();
        $context = [$employee->uuid, (string) Str::uuid(), (string) Str::uuid()];
        $before = EhealthJob::count();
        $failed = $this->pendingOperation('failed-job', CompositionAction::CREATE, $person, ...$context);
        $this->fakeEHealth([
            '*/composition/job/failed-job' => Http::response(['status' => 'FAILED', 'errors' => ['Rejected']]),
            '*/composition' => Http::response(['id' => 'retry-job', 'status' => 'PENDING']),
        ]);
        $this->compositionJob('failed-job')->handle();
        $retry = Repository::composition()->beginCreation(
            $this->draftData($person, ...$context),
            $person,
            auth()->user(),
            legalEntity()->id,
            new SubmissionSnapshot([], []),
        );
        ProcessComposition::track($retry, EHealth::composition()->create([])->validate());
        $this->pendingOperation('other-job', CompositionAction::CREATE, $otherPerson, ...$context);
        $this->pendingOperation('preperson-job', CompositionAction::CREATE, $preperson, ...$context);
        $this->assertSame(JobStatus::FAILED->value, $failed->fresh()->job->status);
        $this->assertSame('Rejected', $failed->fresh()->errorMessage);
        $this->assertSame([$retry->id], CompositionLink::forPatient($person)->pending()->pluck('id')->all());
        $this->assertSame(1, CompositionLink::forPatient($preperson)->count());
        $this->assertSame($before + 4, EhealthJob::count());
    }

    public function test_reservation_checks_the_supplied_actor_and_reloads_the_patient_before_writing(): void
    {
        ['employee' => $employee, 'user' => $author] = $this->compositionFixture();
        $patient = $this->compositionPreperson();
        $data = $this->draftData($patient, $employee->uuid, (string) Str::uuid(), (string) Str::uuid());
        $snapshot = new SubmissionSnapshot([], []);
        $repository = Repository::composition();

        try {
            $repository->beginCreation($data, $patient, User::factory()->create(), legalEntity()->id, $snapshot);
            $this->fail('The submitter must not inherit the signed-in author’s access.');
        } catch (CompositionGuardException $exception) {
            $this->assertSame(__('compositions.errors.encounter_not_selectable'), $exception->getMessage());
            $this->assertFalse(Composition::forPatient($patient)->exists());
        }

        $patient->fresh()->update(['status' => PrepersonStatus::INACTIVE]);
        $this->assertTrue($author->can('createMedicalEvents', $patient));
        try {
            $repository->beginCreation($data, $patient, $author, legalEntity()->id, $snapshot);
            $this->fail('The reservation used the stale active patient.');
        } catch (CompositionGuardException $exception) {
            $this->assertSame(__('preperson.policy.create_medical_events'), $exception->getMessage());
            $this->assertFalse(Composition::forPatient($patient)->exists());
        }
    }

    public function test_a_change_of_custodian_after_authorization_blocks_draft_writes_even_at_the_same_revision(): void
    {
        ['employee' => $employee, 'person' => $patient, 'user' => $author] = $this->compositionFixture();
        $data = $this->draftData($patient, $employee->uuid, (string) Str::uuid(), (string) Str::uuid());
        $repository = Repository::composition();
        $draft = $repository->saveDraft($data, $patient);
        $this->assertTrue($author->can('delete', [$draft, $patient]));
        $otherEntity = (string) Str::uuid();
        $draft->fresh()->custodian()->update(['value' => $otherEntity]);

        try {
            $repository->saveDraft($data, $patient, $draft, $draft->draftRevision);
            $this->fail('The editor overwrote a draft belonging to another entity.');
        } catch (CompositionGuardException $exception) {
            $this->assertSame(__('compositions.errors.draft_changed'), $exception->getMessage());
        }

        try {
            $repository->deleteDraft($draft, $patient, $draft->draftRevision);
            $this->fail('The editor deleted a draft belonging to another entity.');
        } catch (CompositionGuardException $exception) {
            $this->assertSame(__('compositions.errors.draft_changed'), $exception->getMessage());
        }

        $this->assertSame($otherEntity, $draft->fresh()->custodian->value);
        $this->assertSame($draft->draftRevision, $draft->fresh()->draftRevision);
    }

    public function test_an_open_draft_cannot_be_submitted_after_the_preperson_becomes_inactive(): void
    {
        ['employee' => $employee, 'user' => $author] = $this->compositionFixture();
        $patient = $this->compositionPreperson();
        $data = $this->draftData($patient, $employee->uuid, (string) Str::uuid(), (string) Str::uuid());
        $repository = Repository::composition();
        $draft = $repository->saveDraft($data, $patient);
        $this->assertTrue($author->can('update', [$draft, $patient]));

        $patient->fresh()->update(['status' => PrepersonStatus::INACTIVE]);

        try {
            $repository->beginCreation(
                $data,
                $patient,
                $author,
                legalEntity()->id,
                new SubmissionSnapshot([], []),
                $draft,
                $draft->draftRevision,
            );
            $this->fail('A stale patient must not authorize a new submission.');
        } catch (CompositionGuardException $exception) {
            $this->assertSame(__('preperson.policy.create_medical_events'), $exception->getMessage());
            $this->assertSame($draft->draftRevision, $draft->fresh()->draftRevision);
            $this->assertFalse($draft->ehealthLinks()->exists());
        }
    }

    public function test_a_second_reservation_cannot_send_or_duplicate_the_pending_job(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $context = [$employee->uuid, (string) Str::uuid(), (string) Str::uuid()];
        $first = $this->pendingOperation('same-job', CompositionAction::CREATE, $person, ...$context);
        $before = EhealthJob::count();
        try {
            Repository::composition()->beginCreation(
                $this->draftData($person, ...$context),
                $person,
                auth()->user(),
                legalEntity()->id,
                new SubmissionSnapshot([], []),
            );
            $this->fail('Expected the original reservation to block submission.');
        } catch (CompositionGuardException $exception) {
            $this->assertSame($first->pendingMessage, $exception->getMessage());
        }
        $this->assertSame($first->id, CompositionLink::forPatient($person)->sole()->id);
        $this->assertSame($before, EhealthJob::count());
    }
}
