<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use App\Services\Employee\EmployeeRequestProcessor;
use App\Traits\BatchLegalEntityQueries;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Log;
use Throwable;

class EmployeeRequestsSyncAll extends EHealthJob
{
    use BatchLegalEntityQueries;

    public const string BATCH_NAME = 'EmployeeRequestsSyncAll';
    public const string SCOPE_REQUIRED = 'employee_request:read';
    public const string ENTITY = LegalEntity::ENTITY_EMPLOYEE_REQUEST;

    public function handle(): void
    {
        if ($this->batch()?->processedJobs === 0) {
            $this->sendEntityNotification(static::ENTITY, 'started');
        }

        parent::handle();
    }

    protected function sendRequest(string $token): PromiseInterface|EHealthResponse
    {
        Log::info('[EmployeeRequestsSyncAll] Sending request for page ' . $this->page);

        return EHealth::employeeRequest()
            ->withToken($token)
            ->getMany(['edrpou' => $this->legalEntity->edrpou], $this->page);
    }

    protected function processResponse(?EHealthResponse $response): void
    {
        Log::info('[EmployeeRequestsSyncAll] Processing page ' . $this->page);

        $validatedData = $response?->validate() ?? [];

        // Use the service to process the data
        $processor = app(EmployeeRequestProcessor::class);
        $processor->processBatch($validatedData, $this->legalEntity, $this->token);
    }

    protected function getAdditionalMiddleware(): array
    {
        return [new RateLimited('ehealth-employee-request-get')];
    }

    /**
     * Get the next entity job to be scheduled after EmployeeRequestSync completes.
     *
     * If the job is standalone, returns a CompleteSync job for the current legal entity.
     * On first login, EmployeeSync runs request details after employee details have been stored.
     * Regular sync loads pending employee details when permitted, then processes partial requests.
     * When no details are pending, recover account links from stored completed approvals.
     *
     * @return EHealthJob|null
     * @throws Throwable
     */
    protected function getNextEntityJob(): ?EHealthJob
    {
        if ($this->isFirstLogin && !$this->standalone && $this->nextEntity instanceof EmployeeSync) {
            return $this->nextEntity;
        }

        // A restarted batch can use a different token. Check its own session when the original scope flag is absent.
        $canReadEmployeeDetails = $this->batch()?->options['can_read_employee_details']
            ?? ($this->user && $this->token !== ''
                && $this->getSessionToken($this->user, EmployeeDetailsUpsert::SCOPE_REQUIRED) === $this->token);

        $nextEntity = $this->getEmployeeRequestSyncDetailsJob(
            $this->legalEntity,
            $this->nextEntity,
            !$this->standalone && $canReadEmployeeDetails
        );

        // This list already runs on the worker. Recover interrupted approvals before continuing the chain.
        if (!$nextEntity instanceof EmployeeDetailsUpsert && !$nextEntity instanceof EmployeeRequestDetailsUpsert) {
            Repository::employee()->syncEmployeeAccounts([], $this->legalEntity);
        }

        return $this->standalone || !$nextEntity
            ? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin)
            : $nextEntity;
    }
}
