<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeRoleDetails;
use App\Classes\eHealth\Api\Responses\Collections\EmployeeRoleGetMany;
use App\Dto\EmployeeRole\Model as EmployeeRoleData;
use App\Models\Employee\Employee;
use App\Models\EmployeeRole;
use App\Models\HealthcareService;
use RuntimeException;
use Throwable;

class EmployeeRoleRepository
{
    /**
     * Store an employee role created in eHealth, linking it to its employee and healthcare service by uuid.
     *
     * @param  EmployeeRoleData  $data
     * @return EmployeeRole
     * @throws Throwable
     */
    public function store(EmployeeRoleData $data): EmployeeRole
    {
        $employeeRole = objectMapper()->map($data, EmployeeRole::class);
        $employeeRole->employeeId = Employee::whereUuid($data->employeeUuid)->value('id');
        $employeeRole->healthcareServiceId = HealthcareService::whereUuid($data->healthcareServiceUuid)->value('id');
        $employeeRole->saveOrFail();

        return $employeeRole;
    }

    /**
     * Update an employee role with its data from eHealth, e.g. after deactivation.
     * The employee and healthcare service are left as stored, since a role can't be moved to others.
     *
     * @param  EmployeeRole  $employeeRole
     * @param  EmployeeRoleData  $data
     * @return void
     * @throws Throwable
     */
    public function update(EmployeeRole $employeeRole, EmployeeRoleData $data): void
    {
        objectMapper()->map($data, $employeeRole);
        $employeeRole->saveOrFail();
    }

    /**
     * Sync employee roles from the eHealth list of the legal entity, linking them to its employees and healthcare services by uuid.
     *
     * @param  EmployeeRoleGetMany  $employeeRoles
     * @return void
     * @throws RuntimeException When a role belongs to an employee or a healthcare service that isn't synchronized yet
     * @throws Throwable
     */
    public function sync(EmployeeRoleGetMany $employeeRoles): void
    {
        // A plain collection holds the mapped DTOs, since the list collection wraps every item it is created with
        $items = $employeeRoles->toBase()->map(
            static fn(EmployeeRoleDetails $details): EmployeeRoleData => objectMapper()->map($details, EmployeeRoleData::class),
        );

        $employeeUuids = $items->pluck('employeeUuid')->unique();
        $healthcareServiceUuids = $items->pluck('healthcareServiceUuid')->unique();

        $employeeIds = Employee::whereIn('uuid', $employeeUuids)->pluck('id', 'uuid');
        $healthcareServiceIds = HealthcareService::whereIn('uuid', $healthcareServiceUuids)->pluck('id', 'uuid');

        $unsyncedEmployeeUuids = $employeeUuids->diff($employeeIds->keys());
        $unsyncedHealthcareServiceUuids = $healthcareServiceUuids->diff($healthcareServiceIds->keys());

        // A role can't be stored without its employee and healthcare service
        if ($unsyncedEmployeeUuids->isNotEmpty() || $unsyncedHealthcareServiceUuids->isNotEmpty()) {
            throw new RuntimeException(
                'Employee roles of employees or healthcare services that are not synchronized: employees ['
                . $unsyncedEmployeeUuids->implode(', ') . '], healthcare services ['
                . $unsyncedHealthcareServiceUuids->implode(', ') . ']',
            );
        }

        // The upsert bypasses model casts, so the row is taken from the model attributes, already cast for storage
        $rows = $items->map(static fn(EmployeeRoleData $data): array => [
            ...objectMapper()->map($data, EmployeeRole::class)->getAttributes(),
            'employee_id' => $employeeIds[$data->employeeUuid],
            'healthcare_service_id' => $healthcareServiceIds[$data->healthcareServiceUuid],
        ])->all();

        EmployeeRole::upsert($rows, 'uuid', new EmployeeRole()->getFillable());
    }
}
