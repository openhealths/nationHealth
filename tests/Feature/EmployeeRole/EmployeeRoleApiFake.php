<?php

declare(strict_types=1);

namespace Tests\Feature\EmployeeRole;

use App\Classes\eHealth\Api\EmployeeRole as EmployeeRoleApi;
use Tests\Feature\EHealthApiFake;

/**
 * Fake of the eHealth employee role client.
 */
final class EmployeeRoleApiFake extends EHealthApiFake
{
    /**
     * Class of the eHealth API client the fake replaces.
     *
     * @return string
     */
    protected static function client(): string
    {
        return EmployeeRoleApi::class;
    }
}
