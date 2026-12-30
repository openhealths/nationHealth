<?php

declare(strict_types=1);

namespace App\Jobs;

use Throwable;
use App\Core\Arr;
use App\Models\Division;
use App\Core\EHealthJob;
use App\Enums\JobStatus;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use Illuminate\Support\Facades\DB;
use App\Dto\Employee\Model as EmployeeData;
use App\Classes\eHealth\EHealth;
use App\Models\Employee\Employee;
use Illuminate\Support\Facades\Log;
use Illuminate\Queue\SerializesModels;
use App\Classes\eHealth\EHealthResponse;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\RateLimited;
use App\Exceptions\EHealth\EHealthConnectionException;

class EmployeeDetailsUpsert extends EHealthJob
{
    use Dispatchable;
    use SerializesModels;

    public const string BATCH_NAME = 'EmployeeDetailsSync';

    public const string SCOPE_REQUIRED = 'employee:details';

    public const string ENTITY = LegalEntity::ENTITY_EMPLOYEE;

    /** @var array<int, int> */
    protected array $pendingEmployeeIds = [];

    public function __construct(
        public Employee $employee,
        public ?LegalEntity $legalEntity,
        protected ?EHealthJob $nextEntity = null,
        public bool $standalone = false,
        array $pendingEmployeeIds = [],
    ) {
        parent::__construct(legalEntity: $legalEntity, nextEntity: $nextEntity, standalone: $standalone);

        $this->pendingEmployeeIds = $pendingEmployeeIds;
    }

    // Get data from EHealth API

    /**
     * @throws EHealthConnectionException
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse|null
    {
        return EHealth::employee()->withToken($token)->getDetails($this->employee->uuid, groupByEntities: true);
    }

    // Store or update data in the database

    /**
     * Stores Get Employee details and links the employee request found by requestForEmployeeDetails().
     * An empty party_id of the request is filled from the employee.
     * First login and request sync defer linking and roles until both detail stages finish.
     * Save PROCESSED with the details so a new chain can recover the deferred work.
     *
     * @param  EHealthResponse|null  $response
     * @return void
     * @throws Throwable
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        $validatedData = $response->validate();

        Log::info('Processing EmployeeDetailsUpsert for employee:' . $this->employee->id . ', LE:' . ($this->legalEntity->id ?? 'N/A'));

        $divisionUuid = Arr::get($validatedData['division'], 'uuid');
        $divisionId = $divisionUuid ? Division::where('uuid', $divisionUuid)->value('id') : null;

        $this->employee->legalEntityUuid = $this->legalEntity?->uuid;

        $this->employee->save();

        $deferAccountSync = $this->isAccountSyncDeferred();

        DB::transaction(function () use ($validatedData, $divisionUuid, $divisionId, $deferAccountSync): void {
            Repository::employee()->updateEmployeeData(
                $this->employee,
                objectMapper()->map($validatedData['employee'], EmployeeData::class)
            );

            Repository::employee()->updateDetails(
                $this->employee,
                $validatedData['party'],
                $validatedData['documents'],
                $validatedData['phones'],
                $validatedData['educations'] ?? null,
                $validatedData['specialities'] ?? null,
                $validatedData['qualifications'] ?? null,
                $validatedData['scienceDegree'] ?? null
            );

            $this->employee->fill([
                'division_uuid' => $divisionUuid,
                'division_id' => $divisionId,
            ]);

            $this->employee->setSyncStatus($deferAccountSync ? JobStatus::PROCESSED : JobStatus::COMPLETED);
        });

        $this->employee->refresh();
        setPermissionsTeamId($this->employee->legalEntityId);

        if (!$deferAccountSync) {
            Repository::employee()->linkEmployeeRequest($this->employee);
            Repository::party()->syncUserEmployeesAndRoles($this->employee->party, $this->legalEntity);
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
            new RateLimited('ehealth-employee-get')
        ];
    }

    /**
     * Get next entity job if needed
     * PROCESSED positions are recoverable from the database. Forward only IDs from older queue payloads.
     * Reindex both payloads by employee ID because list offsets can overlap.
     *
     * @return EHealthJob|null
     * @throws Throwable
     */
    protected function getNextEntityJob(): ?EHealthJob
    {
        $nextEntity = $this->standalone ? null : $this->nextEntity;

        if ($this->isAccountSyncDeferred()) {
            if ($nextEntity instanceof self) {
                $ids = array_merge($nextEntity->pendingEmployeeIds, $this->pendingEmployeeIds);

                $nextEntity->pendingEmployeeIds = array_combine($ids, $ids);
            } elseif ($nextEntity instanceof EmployeeRequestDetailsUpsert) {
                $nextEntity->addPendingEmployeeIds($this->pendingEmployeeIds);
            } else {
                Repository::employee()->syncEmployeeAccounts($this->pendingEmployeeIds, $this->legalEntity);
            }
        }

        return $nextEntity ?? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin);
    }

    /**
     * Check whether the full chain owns account and role synchronization.
     *
     * @return bool
     */
    protected function isAccountSyncDeferred(): bool
    {
        return $this->isFirstLogin || (!$this->standalone && \in_array($this->batch()?->options['sync_entity'] ?? null, [
            LegalEntity::ENTITY_EMPLOYEE_REQUEST,
            LegalEntity::ENTITY_EMPLOYEE_REQUEST_FULL,
        ], true));
    }
}
