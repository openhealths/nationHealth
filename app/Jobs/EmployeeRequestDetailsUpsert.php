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

        $this->employeeRequest->legalEntityUuid = $this->legalEntity?->uuid;

        $userEmail = Arr::get($validatedData, 'party.email');

        $employeeRequestUser = User::where('email', $userEmail)->first();

        $employeeRequestPartyId = $employeeRequestUser?->partyId;

        $remoteStatus = RequestStatus::tryFrom((string) ($validatedData['status'] ?? ''));
        $isTerminal = in_array($remoteStatus, [RequestStatus::APPROVED, RequestStatus::REJECTED, RequestStatus::EXPIRED], true);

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

        $employee = $employeeUuid
            ? Employee::whereUuid($employeeUuid)->whereLegalEntityId($this->legalEntity?->id)->first()
            : null;

        if ($remoteStatus === RequestStatus::APPROVED && !$employeeUuid) {
            $employee = Repository::employee()->employeeForRequest($this->employeeRequest);
        }

        $fillData = array_merge(
            $response->map(
                $validatedData,
                $this->legalEntity,
                $employeeRequestUser?->id ?? null,
                ($employee?->partyId ?? $employeeRequestPartyId) ?? $this->employeeRequest->partyId,
            ),
            [
                'employee_id' => $employeeUuid ? $employee?->id : $this->employeeRequest->employeeId,
                'sync_status' => $remoteStatus === RequestStatus::APPROVED && !$employee
                    ? JobStatus::PARTIAL->value
                    : JobStatus::COMPLETED->value,
                'inserted_at' => Carbon::parse($validatedData['inserted_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s') ?? Carbon::now(),
            ],
        );

        // Only terminal eHealth decisions get applied_at — not details refresh of still-NEW rows.
        if ($isTerminal) {
            $fillData['applied_at'] = Carbon::parse($validatedData['updated_at'] ?? now())
                ->setTimezone(config('app.timezone'))
                ->format('Y-m-d H:i:s');
        }

        try {
            DB::transaction(function () use ($fillData, $response): void {
                $this->employeeRequest->fill($fillData);

                $this->employeeRequest->save();

                $revisionData['data'] = EHealth::employeeRequest()->mapRevisionData($response);

                // A batch may have superseded this revision while the details were being fetched.
                $revision = $this->employeeRequest->revision()->lockForUpdate()->first();
                $targetEmployeeUuid = data_get($revision?->data, 'employee_uuid');

                if (filled($targetEmployeeUuid)) {
                    $revisionData['data']['employee_uuid'] = $targetEmployeeUuid;
                }

                $revisionData['ehealth_response'] = [ 'data' => $response->getData()];
                if ($revision?->status !== RevisionStatus::OUTDATED) {
                    $revisionData['status'] = RevisionStatus::APPLIED->value;
                }

                Repository::revision()->saveRevision($this->employeeRequest, $revisionData);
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
        $this->linkEmployeesAfterLastRequest($employee);
    }

    /**
     * Postpone employee account linking until the request chain finishes, including regular sync retries.
     *
     * Pass the accumulated employee IDs to the next request job. After the last request,
     * include stored completed approvals, link each position and synchronize roles once per party.
     *
     * @param  Employee|null  $employee  The position resolved for the current approved request, if any.
     * @return void
     * @throws Throwable
     */
    protected function linkEmployeesAfterLastRequest(?Employee $employee): void
    {
        // If the employee exists and has a party ID, queue its ID for account linking after the last request.
        if ($employee?->partyId) {
            $this->pendingEmployeeIds[$employee->id] = $employee->id;
        }

        // Another request may change the email for the same position, even on a different page.
        if (!$this->standalone && $this->nextEntity instanceof self) {
            $this->nextEntity->addPendingEmployeeIds($this->pendingEmployeeIds);

            return;
        }

        // Stored completed approvals may still need account updates even when the current list is empty.
        Repository::employee()->syncEmployeeAccounts($this->pendingEmployeeIds, $this->legalEntity);
    }

    /**
     * Include employees processed by earlier details jobs, even when their requests are already completed.
     *
     * @param  array<int, int>  $employeeIds
     * @return void
     */
    public function addPendingEmployeeIds(array $employeeIds): void
    {
        foreach ($employeeIds as $employeeId) {
            $this->pendingEmployeeIds[$employeeId] = $employeeId;
        }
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
