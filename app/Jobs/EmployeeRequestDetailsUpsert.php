<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\Arr;
use App\Core\EHealthJob;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\User;
use App\Repositories\Repository;
use Carbon\Carbon;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class EmployeeRequestDetailsUpsert extends EHealthJob
{
    use Dispatchable;
    use SerializesModels;

    public const string BATCH_NAME = 'EmployeeRequestDetailsSync';

    public const string SCOPE_REQUIRED = 'employee_request:read';

    public const string ENTITY = LegalEntity::ENTITY_EMPLOYEE_REQUEST;

    protected const int RATE_LIMIT_DELAY = 3;

    /** @var array<int, int> Employee IDs carried between jobs. Older queue payloads omit this field. */
    protected array $pendingEmployeeIds = [];

    /**
     * @param  EmployeeRequest  $employeeRequest
     * @param  LegalEntity|null  $legalEntity
     * @param  EHealthJob|null  $nextEntity
     * @param  bool  $standalone
     * @param  array<int, int>  $pendingEmployeeIds
     */
    public function __construct(
        public EmployeeRequest $employeeRequest,
        public ?LegalEntity $legalEntity,
        protected ?EHealthJob $nextEntity = null,
        public bool $standalone = false,
        array $pendingEmployeeIds = [],
    ) {
        parent::__construct(legalEntity: $legalEntity, nextEntity: $nextEntity, standalone: $standalone);

        $this->pendingEmployeeIds = $pendingEmployeeIds;
    }

    /**
     * Get data from EHealth API
     *
     * @throws EHealthConnectionException
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse|null
    {
        return EHealth::employeeRequest()->withToken($token)->getDetails($this->employeeRequest->uuid);
    }

    /**
     * Store or update data in the database
     *
     * For an APPROVED request, employee_id and party_id are taken from the position returned by
     * Get Employee ID by Employee Request ID. If no UUID is returned, validate the stored link instead.
     * An unresolved APPROVED request remains PARTIAL so the next sync retries the lookup.
     * A returned position that is not stored yet clears the link and leaves the request PARTIAL for the next sync.
     * A refresh retains an OUTDATED revision status so a superseded request stays excluded from account linking.
     * Terminal decisions use the eHealth timestamp and retain the stored request creation time.
     *
     * @param  EHealthResponse|null  $response
     * @return void
     * @throws Throwable
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        $validatedData = $response->validate();

        $validatedData['inserted_at'] = Carbon::parse($validatedData['inserted_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');

        Log::info('Processing EmployeeRequestDetailsUpsert for employee_request:' . $this->employeeRequest->id . ', LE:' . ($this->legalEntity->id ?? 'N/A'));

        $userEmail = Arr::get($validatedData, 'party.email');

        $employeeRequestUser = User::where('email', $userEmail)->first();

        $remoteStatus = RequestStatus::tryFrom((string) ($validatedData['status'] ?? ''));

        $terminalStatuses = [RequestStatus::APPROVED, RequestStatus::REJECTED, RequestStatus::EXPIRED];

        $isTerminal = \in_array($remoteStatus, $terminalStatuses, true);

        $employeeUuid = null;
        if ($remoteStatus === RequestStatus::APPROVED) {
            try {
                $employeeUuid = EHealth::employeeRequest()
                    ->getEmployeeIdWithMisToken($this->employeeRequest->uuid)
                    ->validate()['employee_id'] ?? null;
            } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException|RuntimeException|ValidationException $err) {
                if ($err instanceof EHealthResponseException && $err->isCloudflareBlock()) {
                    throw $err;
                }

                Log::warning('[EmployeeRequestDetailsUpsert] Employee id lookup failed', [
                    'employee_request_id' => $this->employeeRequest->id,
                    'error' => $err->getMessage(),
                ]);
            }
        }

        try {
            DB::transaction(function () use (
                $response,
                $validatedData,
                $employeeRequestUser,
                $employeeUuid,
                $remoteStatus,
                $isTerminal,
                $terminalStatuses
            ): void {
                $request = EmployeeRequest::query()->lockForUpdate()->findOrFail($this->employeeRequest->id);

                // A stale NEW response may arrive after the list confirmed or superseded a local request.
                if (!$isTerminal && \in_array($request->status, $terminalStatuses, true)) {
                    return;
                }

                $employee = null;
                if ($remoteStatus === RequestStatus::APPROVED) {
                    $employee = $employeeUuid
                        ? Employee::whereUuid($employeeUuid)->whereLegalEntityId($this->legalEntity?->id)->first()
                        : Repository::employee()->employeeForRequest($request);
                }

                $fillData = $response->map(
                    $validatedData,
                    $this->legalEntity,
                    $employeeRequestUser?->id,
                    $employee?->partyId ?? $employeeRequestUser?->partyId ?? $request->partyId,
                );
                $fillData['employee_id'] = $employeeUuid ? $employee?->id : $request->employeeId;
                $fillData['sync_status'] = $remoteStatus === RequestStatus::APPROVED && !$employee
                    ? JobStatus::PARTIAL->value
                    : JobStatus::COMPLETED->value;
                $fillData['inserted_at'] = $request->insertedAt ?? $validatedData['inserted_at'];

                // Only terminal eHealth decisions get applied_at — not details refresh of still-NEW rows.
                if ($isTerminal) {
                    $fillData['applied_at'] = Carbon::parse($validatedData['updated_at'])
                        ->setTimezone(config('app.timezone'))
                        ->format('Y-m-d H:i:s');
                }

                $request->legalEntityUuid = $this->legalEntity?->uuid;
                $request->fill($fillData)->save();

                $revisionData['data'] = EHealth::employeeRequest()->mapRevisionData($response);

                // A batch may have superseded this revision while the details were being fetched.
                $revision = $request->revision()->lockForUpdate()->first();
                $targetEmployeeUuid = data_get($revision?->data, 'employee_uuid')
                    ?: data_get($revision?->ehealthResponse, 'data.employee_id');

                if (filled($targetEmployeeUuid)) {
                    $revisionData['data']['employee_uuid'] = $targetEmployeeUuid;
                }

                $revisionData['ehealth_response'] = [ 'data' => $response->getData()];
                if ($revision?->status !== RevisionStatus::OUTDATED) {
                    $revisionData['status'] = RevisionStatus::APPLIED->value;
                }

                Repository::revision()->saveRevision($request, $revisionData);
            });
        } catch (Throwable $exception) {
            Log::error('[EmployeeRequestDetailsUpsert] Failed to save employee request details', [
                'employee_request_id' => $this->employeeRequest->id,
                'legal_entity_id' => $this->legalEntity?->id,
                'exception_type' => $exception::class,
                'error_code' => $exception->getCode(),
                'error' => $exception instanceof QueryException ? null : $exception->getMessage(),
            ]);

            throw $exception;
        }

        // Commit the details before reconciling each party in its own transaction.
        $this->linkEmployeesAfterLastRequest();
    }

    /**
     * Postpone employee account linking until the request chain finishes, including regular sync retries.
     *
     * The database tracks newly approved requests and processed positions. Only older jobs carry employee IDs.
     * After the last request, link each pending position and synchronize roles once per party.
     *
     * @return void
     * @throws Throwable
     */
    protected function linkEmployeesAfterLastRequest(): void
    {
        // Another request may change the email for the same position, even on a different page.
        if (!$this->standalone && $this->nextEntity instanceof self) {
            $this->nextEntity->addPendingEmployeeIds($this->pendingEmployeeIds);

            return;
        }

        // Stored approved requests may still need account updates even when the current list is empty.
        Repository::employee()->syncEmployeeAccounts($this->pendingEmployeeIds, $this->legalEntity);
    }

    /**
     * Include employees processed by earlier details jobs, even when their requests are already completed.
     * Reindex both payloads by employee ID because list offsets can overlap.
     *
     * @param  array<int, int>  $employeeIds
     * @return void
     */
    public function addPendingEmployeeIds(array $employeeIds): void
    {
        $ids = array_merge($this->pendingEmployeeIds, $employeeIds);

        $this->pendingEmployeeIds = array_combine($ids, $ids);
    }

    /**
     * Get additional middleware configurations for the job.
     *
     * @return array Returns an array of middleware configurations to be applied to the job
     */
    protected function getAdditionalMiddleware(): array
    {
        return [
            new RateLimited('ehealth-employee-request-get'),
        ];
    }

    // Get next entity job if needed
    protected function getNextEntityJob(): ?EHealthJob
    {
        return $this->standalone || !$this->nextEntity
            ? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin)
            : $this->nextEntity;
    }
}
