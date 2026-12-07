<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeRoleGetMany;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Queue\Middleware\RateLimited;
use Throwable;

class EmployeeRoleSync extends EHealthJob
{
    public const string BATCH_NAME = 'EmployeeRoleSync';

    public const string SCOPE_REQUIRED = 'employee_role:read';

    public const string ENTITY = LegalEntity::ENTITY_EMPLOYEE_ROLE;

    /**
     * Get data from EHealth API.
     *
     * @param  string  $token
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthResponseException|EHealthValidationException
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse
    {
        return EHealth::employeeRole()
            ->withToken($token)
            ->getMany(['page' => $this->page]);
    }

    /**
     * Store or update data in the database.
     *
     * @param  EHealthResponse|null  $response
     * @return void
     * @throws Throwable
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        /** @var EmployeeRoleGetMany|null $employeeRoles */
        $employeeRoles = $response?->validate();

        if ($employeeRoles === null || $employeeRoles->isEmpty()) {
            return;
        }

        Repository::employeeRole()->sync($employeeRoles);
    }

    /**
     * Get additional middleware configurations for the job.
     *
     * @return array Returns an array of middleware configurations to be applied to the job
     */
    protected function getAdditionalMiddleware(): array
    {
        return [
            new RateLimited('ehealth-employee-role-get'),
        ];
    }

    /**
     * Get next entity job if needed.
     *
     * @return EHealthJob|null
     */
    protected function getNextEntityJob(): ?EHealthJob
    {
        return $this->standalone || !$this->nextEntity
            ? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin)
            : $this->nextEntity;
    }
}
