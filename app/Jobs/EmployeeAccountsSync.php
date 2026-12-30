<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\EHealthResponse;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Finish a one-page manual request sync when only local account recovery remains.
 */
class EmployeeAccountsSync extends CompleteSync
{
    use SerializesModels;

    // Keep this final step in the request batch already recognized by login and manual retries.
    public const string BATCH_NAME = EmployeeRequestDetailsUpsert::BATCH_NAME;
    public const string ENTITY = LegalEntity::ENTITY_EMPLOYEE_REQUEST;

    /**
     * CompleteSync marks the request sync completed only after this step succeeds.
     *
     * @param  EHealthResponse|null  $response
     * @return void
     * @throws Throwable
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        Repository::employee()->syncEmployeeAccounts([], $this->legalEntity);
    }
}
