<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Contracts\SubmittedToEHealth;
use App\Core\EHealthJob;
use App\Core\PollingEHealthJob;
use App\Enums\JobStatus;
use App\Enums\ResponseStatus;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\EhealthJob as EhealthJobModel;
use App\Models\EhealthLink;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\User;
use App\Notifications\RemoteEHealthLinksNotification;
use App\Repositories\MedicalEvents\Repository;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use InvalidArgumentException;
use Throwable;

/**
 * Polls an eHealth job until the application can apply its result.
 *
 * Use forLink() when queueing a stored link. ProcessEpisode handles episode creation,
 * closing and cancellation. ProcessSignedRecord promotes drafts for encounters,
 * procedures and diagnostic reports. This class handles care plans, activities,
 * referrals and approvals directly.
 *
 * Compositions share the reservation created by startSubmission(), but ProcessComposition
 * polls a different endpoint and verifies the resulting document.
 */
class RemoteEHealthLinksProcessing extends PollingEHealthJob
{
    public const string BATCH_NAME = 'RemoteEHealthLinksProcessing';

    public const string SCOPE_REQUIRED = 'approval:create';

    /** @var array<class-string, class-string<AbstractSignedSubmission>> */
    private const array SIGNED_PROCESSORS = [
        Episode::class => ProcessEpisode::class,
        Encounter::class => ProcessSignedRecord::class,
        Procedure::class => ProcessSignedRecord::class,
        DiagnosticReport::class => ProcessSignedRecord::class,
    ];

    protected bool $stillPending = false;

    public function __construct(
        public EhealthLink $eHealthLink,
        public ?LegalEntity $legalEntity,
        protected ?EHealthJob $nextEntity = null,
        public bool $standalone = false,
    ) {
        parent::__construct(legalEntity: $legalEntity, nextEntity: $nextEntity, standalone: $standalone);
    }

    /**
     * Choose the worker from the stored record type so a resumed sync uses the same
     * completion rules as the original submission.
     *
     * @param  EHealthJob|null  $nextEntity  Next job in the sync chain.
     * @param  bool  $standalone  Follow only this link without advancing the sync chain.
     */
    public static function forLink(EhealthLink $eHealthLink, ?LegalEntity $legalEntity, ?EHealthJob $nextEntity = null, bool $standalone = false): self
    {
        return self::signedProcessorFor($eHealthLink, $legalEntity, $nextEntity, $standalone)
            ?? new self($eHealthLink, $legalEntity, $nextEntity, $standalone);
    }

    /**
     * Reserve a submission before sending it so an uncertain response cannot cause a duplicate.
     *
     * @param  SubmittedToEHealth  $record
     * @param  array  $requestData  Request snapshot or workflow metadata
     * @param  JobStatus  $initialStatus
     * @return EhealthLink
     */
    public static function startSubmission(SubmittedToEHealth $record, array $requestData, JobStatus $initialStatus = JobStatus::PENDING): EhealthLink
    {
        // A manual check or a worker retry may finish the signed record under a different user.
        if (isset(self::SIGNED_PROCESSORS[$record::class])) {
            $requestData['userId'] = Auth::id();
        }

        return $record->ehealthLinks()->create([
            'ehealth_job_id' => EhealthJobModel::create([
                'processing_method' => ResponseStatus::ASYNC->name,
                'status' => $initialStatus->value,
                'request_data' => $requestData,
            ])->id,
            'entity' => 'job',
            'status' => $initialStatus->value,
        ]);
    }

    /**
     * Save the receipt before queueing the first poll so a manual check can find the job
     * even if dispatch fails.
     *
     * @param  EhealthLink  $link
     * @param  array  $responseData  Receipt with the job URL first in links, before any resource URLs.
     * @return void
     * @throws Throwable
     */
    public static function track(EhealthLink $link, array $responseData): void
    {
        $link->job->update(['response_data' => $responseData]);
        $link->update(['href' => $responseData['links'][0]['href']]);

        Bus::batch([self::forLink($link, legalEntity(), standalone: true)])
            ->withOption('legal_entity_id', legalEntity()->id)
            ->withOption('token', config('ehealth.api.oauth.bearer_token') |> Session::get(...) |> Crypt::encryptString(...))
            ->withOption('user', Auth::user())
            ->name(self::BATCH_NAME)
            ->onQueue('sync')
            ->dispatch();
    }

    /**
     * Apply a result obtained by a manual check or a care plan or referral workflow.
     * A worker may finish the same submission while the check is in progress. Only
     * the caller that completes the pending submission sends a notification.
     *
     * @param  EhealthLink  $link
     * @param  array  $jobData  Processing details of the job
     * @param  User  $user  User checking the result
     * @param  LegalEntity|null  $legalEntity  Organization for automatic inpatient approval.
     * @param  string|null  $bearerToken  Session token for queueing that approval.
     * @return void
     * @throws Throwable
     */
    public static function finishSubmission(EhealthLink $link, array $jobData, User $user, ?LegalEntity $legalEntity = null, ?string $bearerToken = null): void
    {
        // Both the queued job and the user opening the details finish it, so whichever comes second leaves it as it is
        if ($link->status !== JobStatus::PENDING->value) {
            return;
        }

        $processor = self::signedProcessorFor($link, $legalEntity);
        if ($processor !== null) {
            $processor->completeSignedSubmission($jobData, $user);

            return;
        }

        $record = $link->linkable;
        $status = strtolower((string) $jobData['status']);
        if ($record instanceof CarePlan || $record instanceof CarePlanActivity || $record instanceof ServiceRequestRequest) {
            $repository = $record instanceof ServiceRequestRequest ? Repository::serviceRequest() : \App\Repositories\Repository::carePlan();
            $queueInpatientApproval = $status === 'processed' && $record instanceof CarePlan && $legalEntity !== null && filled($bearerToken)
                && data_get($link->job->request_data, 'resource.status') === 'draft'
                && data_get($link->job->request_data, 'changes.status') === 'new'
                && app(\App\Services\MedicalEvents\CarePlanApprovalService::class)->skipsPatientOtp($record, $legalEntity);
            $finished = $record instanceof CarePlan
                ? $repository->finishSubmission($link, $jobData, $queueInpatientApproval)
                : $repository->finishSubmission($link, $jobData);
            if ($finished) {
                $message = $status === 'processed' ? 'care-plan.submission_processed' : 'care-plan.submission_rejected';
                $user->notify(new RemoteEHealthLinksNotification(__($message), $status === 'processed' ? 'success' : 'error'));
                if ($queueInpatientApproval) {
                    try {
                        $repository->queueInpatientApproval($link, $legalEntity, $user, $bearerToken);
                    } catch (Throwable $exception) {
                        $repository->setInpatientApprovalProgress($link, 'failed');
                        Log::warning('Automatic inpatient approval could not be queued', ['submissionId' => $link->id, 'exceptionType' => $exception::class]);
                    }
                }
            }

            return;
        }

        throw new InvalidArgumentException('Unsupported submission type: ' . $link->linkableType);
    }

    /**
     * Look up the job by ID. If that endpoint returns 404, try the URL from the receipt.
     *
     * @param  string  $token
     * @return PromiseInterface|EHealthResponse|null
     * @throws EHealthResponseException|EHealthValidationException
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse|null
    {
        $entity = $this->eHealthLink->entity;

        switch ($entity) {
            case 'job':
                $jobHref = (string) $this->eHealthLink->href;
                $jobUuid = basename($jobHref);
                $jobApi = EHealth::job()->withToken($token);

                try {
                    return $jobApi->getDetails($jobUuid);
                } catch (EHealthResponseException $exception) {
                    if ($exception->response->status() !== 404) {
                        throw $exception;
                    }

                    return $jobApi->getDetailsByHref($jobHref);
                }
                // TODO: fill the entities below with the correct API calls and data processing logic
            case 'encounter':
                return null;
            case 'condition':
                return null;
            case 'observation':
                return null;
            case 'allergy_intolerance':
                return null;
            case 'immunization':
                return null;
            case 'risk_assessment':
                return null;
            case 'device':
                return null;
            case 'medication_statement':
                return null;
            case 'medication_administration':
                return null;
            case 'diagnostic_report':
                return null;
            case 'procedure':
                return null;
            case 'specimen':
                return null;
            case 'device_dispense':
                return null;
            case 'device_association':
                return null;
            case 'detected_issue':
                return null;
            default:
                throw new InvalidArgumentException("Unsupported entity type: $entity");
        }
    }

    /**
     * Schedule another poll for pending jobs. For signed records, an unknown status
     * also stays pending because it does not prove acceptance or rejection.
     *
     * @param  EHealthResponse|null  $response
     * @return void
     * @throws Throwable
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        if (\is_null($response)) {
            return;
        }

        $responseData = $response->validate();
        $statusCode = $responseData['status_code'] ?? $response->getStatusCode() ?? null;
        $status = strtolower((string) ($responseData['status'] ?? ''));

        // Older batches serialized signed submissions as the parent job.
        $processor = $this instanceof AbstractSignedSubmission ? $this : self::signedProcessorFor($this->eHealthLink, $this->legalEntity);
        $pending = $processor !== null
            ? JobStatus::signedSubmissionResult($status) === null
            : in_array($status, ['pending', 'processing', 'accepted', 'queued'], true);
        if ($pending) {
            $this->stillPending = true;
            $this->releaseForPolling();

            return;
        }

        if ($processor !== null) {
            $this->eHealthLink->refresh();
            $processor->completeSignedSubmission($responseData, $this->user);

            return;
        }

        if ($this->eHealthLink->linkable instanceof SubmittedToEHealth) {
            $record = $this->eHealthLink->linkable;
            $detailsPending = false;
            try {
                if ($status === 'processed' && !isset($responseData['response_data']) && !isset($responseData['result']) && !isset($responseData['data'])
                    && ($record instanceof CarePlan || $record instanceof CarePlanActivity)
                    && !empty($responseData['links'])) {
                    // Medical Events jobs can return only links. Fetch the confirmed resource in the queue.
                    $plan = $record instanceof CarePlan ? $record : $record->carePlan;
                    $responseData['response_data'] = $record instanceof CarePlan
                        ? EHealth::carePlan()->withToken($this->token)->getDetails($plan->person->uuid, $plan->uuid)->validate()
                        : EHealth::carePlanActivity()->withToken($this->token)->getDetails($plan->person->uuid, $plan->uuid, $record->uuid)->validate();
                }
                if ($status === 'processed' && $record instanceof CarePlanActivity
                    && data_get($this->eHealthLink->job->request_data, 'changes.status') === 'scheduled') {
                    // The first registered activity can activate its parent; only the remote detail proves that transition.
                    $plan = $record->carePlan;
                    $responseData['carePlanResource'] = EHealth::carePlan()->withToken($this->token)
                        ->getDetails($plan->person->uuid, $plan->uuid)->validate();
                }
                if ($status === 'processed' && $record instanceof ServiceRequestRequest && !isset($responseData['response_data']) && !isset($responseData['result']) && !isset($responseData['data']) && !empty($responseData['links'])) {
                    $responseData['response_data'] = EHealth::serviceRequest()->withToken($this->token)
                        ->getById($record->person->uuid, $record->uuid)->validate();
                }
                if ($status === 'processed' && $record instanceof ServiceRequestRequest && $this->legalEntity !== null) {
                    $activity = Repository::serviceRequest()->relatedCarePlanActivity($record, $this->legalEntity->id);
                    if ($activity !== null) {
                        $responseData['carePlanActivityResource'] = EHealth::carePlanActivity()->withToken($this->token)
                            ->getDetails($activity->carePlan->person->uuid, $activity->carePlan->uuid, $activity->uuid)->validate();
                    }
                }
            } catch (\App\Exceptions\EHealth\EHealthConnectionException|EHealthResponseException $exception) {
                $detailsPending = true;
                $responseData['detailSyncPending'] = true;
                Log::warning('Confirmed clinical operation details could not be refreshed', ['eHealthLinkId' => $this->eHealthLink->id, 'exceptionType' => $exception::class]);
            }
            self::finishSubmission($this->eHealthLink->refresh(), $responseData, $this->user, $this->legalEntity, $this->token);
            if ($detailsPending) {
                $this->user->notify(new RemoteEHealthLinksNotification(__('care-plan.submission_details_pending'), 'warning'));
            }

            return;
        }

        if ($this->eHealthLink->linkable instanceof Approval && data_get($this->eHealthLink->job->request_data, 'operation') === 'resendSms') {
            if ($status !== 'processed' || !in_array((int) $statusCode, [200, 201, 204], true)) {
                $responseData['status'] = 'failed';
            }
            Repository::approval()->finishCarePlanSmsResend($this->eHealthLink, $responseData);
            if ($responseData['status'] === 'failed') {
                $approval = $this->eHealthLink->linkable;
                Cache::forget('care-plan-otp-resend:' . $approval->approvable->person->uuid . ':' . $approval->uuid);
            }

            return;
        }

        if ($status === 'processed' && in_array((int) $statusCode, [200, 201], true)) {
            if ($this->eHealthLink->linkableType === Approval::class) {
                $approvalData = \App\Classes\eHealth\Api\Approval::validateResourceData($responseData);
                Repository::approval()->completeCarePlanRequest($this->eHealthLink, $approvalData);
                $approval = $this->eHealthLink->fresh()->linkable;
                $plan = $approval->approvable;
                if (!$approval->getAttribute('is_verified') && $plan instanceof CarePlan
                    && data_get($this->eHealthLink->job->request_data, 'confirmWithoutOtp') === true
                    && app(\App\Services\MedicalEvents\CarePlanApprovalService::class)->skipsPatientOtp($plan, $this->legalEntity)) {
                    try {
                        app(\App\Services\MedicalEvents\CarePlanApprovalService::class)->confirmWithoutOtp(
                            $plan->person->uuid,
                            $approval->uuid,
                            $this->token,
                        );
                    } catch (Throwable $exception) {
                        Repository::approval()->recordConfirmationError($this->eHealthLink);
                        throw $exception;
                    }
                }
            }

            return;
        } elseif (strtolower($status) === strtolower(JobStatus::FAILED->value)) {
            if ($this->eHealthLink->linkableType === Approval::class) {
                $this->eHealthLink->linkable->update(['status' => JobStatus::FAILED->value]);
            }

            $this->eHealthLink->job()->update(['status' => strtoupper($status)]);

            $this->eHealthLink->update(
                [
                    'status' => strtoupper($status),
                    'error' => $responseData['error'] ?? null,
                    'error_code' => $statusCode ?? null,
                ],
            );

            Log::error('EHealthLink: EHealth reject an link request', [
                'eHealthLinkId' => $this->eHealthLink->id,
                'statusCode' => $statusCode,
                'error' => $responseData['error'] ?? null,
            ]);
        }

        // Send notification to the user about the failed request but job will not be retried, so we don't need to release it back to the queue
        if ($this->eHealthLink->linkableType === Approval::class) {
            $message = __('patients.errors.approval_not_created') . ' ' . (new EHealthValidationException($responseData))->getFormattedMessage();

            $this->user->notify(new RemoteEHealthLinksNotification($message, 'error'));

            return;
        }

        $this->user->notify(new RemoteEHealthLinksNotification(__('EhealthLink: система eHealth відхилила запит'), (string) $statusCode));
    }

    /** Finish a failed SMS resend so the modal does not keep waiting for an exhausted job. */
    public function failed(?Throwable $exception): void
    {
        if (data_get($this->eHealthLink->job?->request_data, 'operation') === 'resendSms') {
            Repository::approval()->finishCarePlanSmsResend($this->eHealthLink, ['status' => 'failed']);
            $approval = $this->eHealthLink->linkable;
            Cache::forget('care-plan-otp-resend:' . $approval->approvable->person->uuid . ':' . $approval->uuid);

            return;
        }
        parent::failed($exception);
    }

    /**
     * Releasing a job does not stop the parent handler from asking for the next job.
     * Keep the sync chain on this link until polling finishes.
     *
     * @return EHealthJob|null
     */
    protected function getNextEntityJob(): ?EHealthJob
    {
        if ($this->stillPending || $this->standalone) {
            return null;
        }

        return $this->nextEntity ?? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin);
    }

    /**
     * A standalone submission must not change the organization's sync status.
     *
     * @param  JobStatus  $status
     * @return void
     */
    protected function setEntityStatus(JobStatus $status): void
    {
        if ($this->standalone) {
            return;
        }

        parent::setEntityStatus($status);
    }

    /**
     * Select the permission a replacement session needs to resume polling.
     * Older batches may still store a signed submission as the parent job.
     */
    protected function requiredScope(): string
    {
        $processor = self::SIGNED_PROCESSORS[$this->eHealthLink->linkableType] ?? null;
        if ($processor !== null) {
            return $processor::SCOPE_REQUIRED;
        }

        if ($this->eHealthLink->linkable instanceof ServiceRequestRequest) {
            return $this->eHealthLink->job->request_data['requiredScope'] ?? 'service_request:write';
        }

        return $this->eHealthLink->linkable instanceof CarePlan
            || $this->eHealthLink->linkable instanceof CarePlanActivity
            ? 'care_plan:write'
            : parent::requiredScope();
    }

    /**
     * Reserve a care plan, activity or referral operation before sending it to eHealth.
     * If acceptance is uncertain, keep the reservation to prevent a duplicate write.
     *
     * @param  callable(): EHealthResponse  $send  Sends the operation once.
     * @return array|null Immediate result, or null when polling or reconciliation is needed.
     * @throws Throwable
     */
    public static function submitOperation(CarePlan|CarePlanActivity|ServiceRequestRequest $record, array $changes, callable $send, ?string $requiredScope = null, array $operationContext = []): ?array
    {
        $link = $record instanceof ServiceRequestRequest
            ? Repository::serviceRequest()->beginSubmission($record, $changes, $requiredScope ?? 'service_request:write', $operationContext)
            : \App\Repositories\Repository::carePlan()->beginSubmission($record, $changes);
        try {
            $response = $send();
        } catch (Throwable $exception) {
            // A timeout or server failure may follow acceptance. Keep the duplicate guard until reconciliation.
            if ($exception instanceof EHealthValidationException
                || ($exception instanceof EHealthResponseException && $exception->getCode() >= 400 && $exception->getCode() < 500 && $exception->getCode() !== 408)) {
                $link->markAsFailed();
            } else {
                Log::warning('Clinical submission outcome is unconfirmed', [
                    'submissionId' => $link->id, 'exceptionType' => $exception::class, 'responseCode' => $exception->getCode(),
                ]);
                Session::flash('warning', __('care-plan.submission_unconfirmed'));
            }
            throw $exception;
        }
        $data = $response->validate();
        $status = strtolower((string) ($data['status'] ?? ''));
        if (isset($data['error']) || in_array($status, ['failed', 'rejected', 'error'], true)) {
            $link->markAsFailed();
            throw new EHealthValidationException($data, $response->errorTranslator());
        }
        $jobLink = collect($data['links'] ?? [])->first(static fn(array $candidate): bool => str_contains(strtolower((string) ($candidate['href'] ?? '')), '/jobs/'));
        if ($jobLink !== null) {
            $data['links'] = [$jobLink, ...array_values(array_filter($data['links'], static fn(array $candidate): bool => $candidate !== $jobLink))];
        }
        $href = $data['links'][0]['href'] ?? null;
        if ($jobLink === null && !empty($data['job_id'])) {
            $href = '/api/jobs/' . $data['job_id'];
            $data['links'][0]['href'] = $href;
        }
        if (is_string($href) && str_contains(strtolower($href), '/jobs/')) {
            self::track($link, $data);

            return null;
        }
        if ($data === [] || in_array($status, ['pending', 'processing', 'accepted', 'queued'], true) || $response->getStatusCode() === 202) {
            $link->job()->update(['response_data' => $data]);
            Log::warning('Clinical submission has no trackable job', ['submissionId' => $link->id, 'responseStatus' => $status]);
            Session::flash('warning', __('care-plan.submission_unconfirmed'));

            return null;
        }
        self::finishSubmission($link, ['status' => 'processed', 'result' => $data], Auth::user(), legalEntity(), Session::get(config('ehealth.api.oauth.bearer_token')));

        return $data;
    }

    /**
     * Resolve the signed record processor for queued jobs and manual checks alike.
     * Return null for workflows outside AbstractSignedSubmission.
     */
    private static function signedProcessorFor(
        EhealthLink $link,
        ?LegalEntity $legalEntity,
        ?EHealthJob $nextEntity = null,
        bool $standalone = true,
    ): ?AbstractSignedSubmission {
        $processor = self::SIGNED_PROCESSORS[$link->linkableType] ?? null;

        return $processor === null ? null : new $processor($link, $legalEntity, $nextEntity, $standalone);
    }
}
