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
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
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

    public function __construct(
        public EmployeeRequest $employeeRequest,
        public ?LegalEntity $legalEntity,
        protected ?EHealthJob $nextEntity = null,
        public bool $standalone = false,
    ) {
        parent::__construct(legalEntity: $legalEntity, nextEntity: $nextEntity, standalone: $standalone);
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
     * Get Employee ID by Employee Request ID. On a failed lookup the stored link is kept.
     * A returned position that is not stored yet clears the link and leaves the request PARTIAL for the next sync.
     *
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

        $fillData = array_merge(
            $response->map(
                $validatedData,
                $this->legalEntity,
                $employeeRequestUser?->id ?? null,
                ($employee?->partyId ?? $employeeRequestPartyId) ?? $this->employeeRequest->partyId,
            ),
            [
                'employee_id' => $employeeUuid ? $employee?->id : $this->employeeRequest->employeeId,
                'sync_status' => ($employeeUuid && !$employee) ? JobStatus::PARTIAL->value : JobStatus::COMPLETED->value,
                'inserted_at' => Carbon::parse($validatedData['inserted_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s') ?? Carbon::now(),
            ],
        );

        // Only terminal eHealth decisions get applied_at — not details refresh of still-NEW rows.
        if ($isTerminal) {
            $fillData['applied_at'] = Carbon::parse($validatedData['updated_at'] ?? now())
                ->setTimezone(config('app.timezone'))
                ->format('Y-m-d H:i:s');
        }

        $this->employeeRequest->fill($fillData);

        $this->employeeRequest->save();

        $revisionData['data'] = EHealth::employeeRequest()->mapRevisionData($response);
        $revisionData['ehealth_response'] = [ 'data' => $response->getData()];
        $revisionData['status'] = RevisionStatus::APPLIED->value;

        Repository::revision()->saveRevision($this->employeeRequest, $revisionData);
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
