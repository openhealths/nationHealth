<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\Api\Patient\Composition as CompositionApi;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Dto\Composition\Integration\Model as IntegrationData;
use App\Dto\Composition\Model as CompositionData;
use App\Dto\Composition\SubmissionSnapshot;
use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionJobStatus;
use App\Enums\JobStatus;
use App\Exceptions\MedicalEvents\CompositionSubmissionException;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\CompositionLink;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use App\Traits\PollsEHealthJobs;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Follow one Composition submission until its outcome can be verified and stored locally.
 * A retry reads the result of the original request. It must never repeat the clinical write.
 */
class ProcessComposition extends EHealthJob
{
    use PollsEHealthJobs;

    public const string BATCH_NAME = 'ProcessComposition';

    public const string SCOPE_REQUIRED = 'composition:read';

    public function __construct(public CompositionLink $operation, LegalEntity $legalEntity)
    {
        parent::__construct(legalEntity: $legalEntity, standalone: true);
    }

    /**
     * Only the submitter can resume polling. The default sync failure handler can switch users.
     * A worker failure does not mean eHealth rejected the submission.
     */
    public function failed(?Throwable $exception): void
    {
        $this->operation = $this->submission();
        $options = $this->batch()?->options ?? [];
        Repository::composition()->suspendSubmission(
            $this->operation,
            $this->user?->id ?? $options['user']->id ?? null,
            $this->legalEntity?->id ?? $options['legal_entity_id'] ?? null,
        );
        Log::warning('Composition polling suspended', [
            'operationId' => $this->operation->id, 'exception' => $exception ? $exception::class : null,
        ]);
    }

    /**
     * Composition receipts identify the job by ID rather than links[0].href.
     *
     * @param  array{id: string, status: string}  $receipt
     */
    public static function track(CompositionLink $operation, array $receipt): void
    {
        Repository::composition()->trackSubmission($operation, $receipt);
        if ($operation->status === JobStatus::PENDING->value) {
            self::queuePolling($operation, session(config('ehealth.api.oauth.bearer_token')));
        }
    }

    /**
     * Resume status checks with a fresh session. Never send the clinical request again.
     */
    public static function resumePolling(Person|Preperson $patient, ?int $linkId = null): void
    {
        $token = session(config('ehealth.api.oauth.bearer_token'));
        $user = Auth::user();
        if (!$token || !$user || $user->cannot(static::SCOPE_REQUIRED)) {
            return;
        }

        $repository = Repository::composition();
        foreach ($repository->suspendedSubmissions($patient, $linkId) as $operation) {
            if ($user->can('resumeSubmission', [Composition::class, $operation]) && $repository->resumeSubmission($operation)) {
                self::queuePolling($operation, $token);
            }
        }
    }

    /**
     * A missing receipt leaves no job to poll. Read back the document to verify the outcome.
     */
    public static function recover(Person|Preperson $patient, int $id, CompositionApi $api): bool
    {
        $operation = Repository::composition()->findRecoverableSubmissionOrFail($patient, $id, Auth::user(), legalEntity()->id);

        return self::importResult($operation, $patient, $api, ['status' => CompositionJobStatus::DONE->value]);
    }

    /**
     * Another worker may have finished or suspended the job while this poll was waiting.
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse|null
    {
        $this->operation = $this->submission();
        if ($this->operation->job->status !== JobStatus::PENDING->value || !$this->operation->remoteJobId) {
            return null;
        }

        return EHealth::composition()->withToken($token)->getAsyncJobStatus($this->operation->remoteJobId);
    }

    /**
     * A skipped request needs no further polling.
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        if ($response === null) {
            return;
        }

        if (!$this->processResult($response->validate())) {
            $this->releaseForPolling();
        }
    }

    /**
     * eHealth can report DONE before the updated document is available.
     *
     * @param  array{status: string, compositionUuid: ?string, errors: list<string>}  $result
     * @return bool False when the worker should poll again.
     */
    protected function processResult(array $result): bool
    {
        $operation = $this->operation;
        if ($operation->job->status !== JobStatus::PENDING->value) {
            return true;
        }
        if ($result['status'] === CompositionJobStatus::FAILED->value) {
            Repository::composition()->failSubmission($operation, $result['errors'] ?? []);

            return true;
        }
        if ($result['status'] !== CompositionJobStatus::DONE->value || !$operation->episodeUuid) {
            return false;
        }

        // The remote job may finish before the document is readable. Keep its ID across retries.
        $result['compositionUuid'] ??= $operation->job->response_data['compositionUuid'] ?? null;
        if (!Repository::composition()->saveSubmissionResult($operation, $result)) {
            return true;
        }

        $record = $operation->composition;
        $patient = $record->personId ? Person::findOrFail($record->personId) : Preperson::findOrFail($record->prepersonId);

        return self::importResult($operation, $patient, EHealth::composition()->withToken($this->token), $result);
    }

    /**
     * Share the user's polling limit across workers and allow only one poll per submission at a time.
     */
    protected function getAdditionalMiddleware(): array
    {
        return [
            new RateLimited('ehealth-remote-job-get'),
            (new WithoutOverlapping('composition-job:' . $this->operation->ehealthJobId))
                ->releaseAfter(5)
                ->expireAfter(120),
        ];
    }

    /**
     * Polling one submission must not change the legal entity's synchronization status.
     */
    protected function setEntityStatus(JobStatus $status): void {}

    /**
     * Search can identify a single candidate, but only its full details can confirm the result.
     */
    protected static function document(CompositionApi $api, CompositionLink $operation, Person|Preperson $patient, ?string $resultUuid): ?CompositionData
    {
        $uuid = $operation->composition?->uuid ?? $resultUuid;
        if (($resultUuid !== null && $resultUuid !== $uuid) || !$operation->episodeUuid || !$operation->encounterUuid) {
            return null;
        }

        if (!$uuid && $operation->action === CompositionAction::CREATE) {
            // A receipt may lack the document UUID. Never guess between two matches.
            $compositions = $api->getBySearchParams([
                'subject' => $patient->uuid, 'encounter' => $operation->encounterUuid, 'type' => $operation->compositionType->value,
                'limit' => 2,
            ])->validate();
            $matches = $compositions->toBase()->pluck('identifier.value')->unique();
            $uuid = $matches->count() === 1 ? $matches->first() : null;
        }
        if (!$uuid) {
            return null;
        }

        $document = $api->getById($patient->uuid, $uuid, $operation->episodeUuid, $operation->encounterUuid)->validate();
        $data = objectMapper()->map($document, new CompositionData($patient, $operation->episodeUuid));

        return $data->uuid === $uuid ? $data : null;
    }

    /**
     * @return list<IntegrationData>
     */
    protected static function integrations(CompositionApi $api, CompositionLink $operation, Person|Preperson $patient, string $uuid): array
    {
        $items = $api->getIntegrationData($patient->uuid, $uuid, $operation->episodeUuid, $operation->encounterUuid)->validate();

        return IntegrationData::mapMany($items);
    }

    /**
     * Jobs queued before the link table migration still carry the old link ID.
     * Only the eHealth job ID stayed the same.
     */
    private function submission(): CompositionLink
    {
        return CompositionLink::with(['job', 'composition'])->where('ehealth_job_id', $this->operation->ehealthJobId)->sole();
    }

    /**
     * Keep the receipt available for recovery if the queue cannot accept the job.
     */
    private static function queuePolling(CompositionLink $operation, ?string $token): void
    {
        try {
            if (!$token) {
                throw new CompositionSubmissionException(__('compositions.errors.submission_unavailable'));
            }
            Bus::batch([new static($operation->withoutRelations(), legalEntity())])
                ->withOption('legal_entity_id', legalEntity()->id)
                ->withOption('token', Crypt::encryptString($token))
                ->withOption('user', Auth::user())
                ->name(static::BATCH_NAME)
                ->onQueue('sync')
                ->dispatch();
        } catch (Throwable $exception) {
            Log::error('Could not start composition polling', ['operationId' => $operation->id, 'exception' => $exception::class]);
            Repository::composition()->suspendSubmission($operation);

            throw new CompositionSubmissionException(__('compositions.errors.polling_suspended'), $exception, $operation->remoteJobId);
        }
    }

    /**
     * Both polling and manual recovery must verify the document before completing the submission.
     * A job ID alone cannot identify a document found through search.
     */
    private static function importResult(CompositionLink $operation, Person|Preperson $patient, CompositionApi $api, array $result): bool
    {
        $resultUuid = $result['compositionUuid'] ?? null;
        $data = self::document($api, $operation, $patient, $resultUuid);
        if (!$data || !Repository::composition()->matchesSubmissionResult($operation, $data, $patient)) {
            return false;
        }

        $untracked = $operation->remoteJobId === null;
        if ($operation->action === CompositionAction::CREATE && ($untracked || (!$resultUuid && !$operation->composition?->uuid))) {
            // An earlier conclusion from the same encounter cannot confirm this creation.
            $snapshot = $operation->submissionSnapshot;
            if (!$snapshot || !$data->date || CarbonImmutable::parse($data->date, 'UTC')->lt($operation->createdAt)
                || !Repository::composition()->matchesClinicalFields(new SubmissionSnapshot(...$snapshot), $data)) {
                return false;
            }
        }

        $integrations = null;
        if ($operation->action === CompositionAction::ERLN_RETRY) {
            $integrations = self::integrations($api, $operation, $patient, $data->uuid);
            if (!self::hasNewErlnResult($operation, $integrations)) {
                return false;
            }
        }

        return Repository::composition()->finishSubmission($operation, $patient, $data, $result, $integrations);
    }

    /**
     * The document stays FINAL even if the retry never reached the registry.
     *
     * @param  list<IntegrationData>  $items
     */
    private static function hasNewErlnResult(CompositionLink $operation, array $items): bool
    {
        $erln = collect($items)->where('component', 'ERLN')->firstWhere('type', 'CREATE_ERLN_RECORD');

        if (!$erln || in_array($erln->taskStatus, ['PENDING', 'IN_PROGRESS'], true)
            || !in_array($erln->integrationStatus, ['DONE', 'SUCCESS', 'ERROR'], true)) {
            return false;
        }

        // A retry starts from ERROR. Without a timestamp only a tracked success proves a change.
        if (!$erln->ehealthUpdatedAt) {
            return $operation->remoteJobId !== null && $erln->integrationStatus !== 'ERROR';
        }

        return CarbonImmutable::parse($erln->ehealthUpdatedAt, 'UTC')->gt($operation->createdAt);
    }
}
