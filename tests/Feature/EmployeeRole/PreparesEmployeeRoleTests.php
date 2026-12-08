<?php

declare(strict_types=1);

namespace Tests\Feature\EmployeeRole;

use App\Enums\EmployeeRole\Status;
use App\Models\Employee\Employee;
use App\Models\EmployeeRole;
use App\Models\HealthcareService;

/**
 * Setup the employee role tests share: an employee role in the shape eHealth returns it. Building the response needs
 * the WithFaker trait in the test class.
 */
trait PreparesEmployeeRoleTests
{
    /**
     * Active role of the employee in the healthcare service, in the shape eHealth returns an employee role, unless
     * overridden.
     *
     * @param  Employee  $employee
     * @param  HealthcareService  $healthcareService
     * @param  array  $overrides
     * @return array
     */
    protected function ehealthEmployeeRole(Employee $employee, HealthcareService $healthcareService, array $overrides = []): array
    {
        return array_replace([
            'id' => $this->faker->uuid(),
            'employee_id' => $employee->uuid,
            'healthcare_service_id' => $healthcareService->uuid,
            'start_date' => '2026-01-01T00:00:00.000000Z',
            'end_date' => null,
            'status' => Status::ACTIVE->value,
            'is_active' => true,
            'inserted_at' => '2026-01-01T00:00:00.000000Z',
            'inserted_by' => $this->faker->uuid(),
            'updated_at' => '2026-10-20T10:00:00.000000Z',
            'updated_by' => $this->faker->uuid(),
        ], $overrides);
    }

    /**
     * The first page of the employee role list with the given roles, as eHealth returns it. The list holds only these
     * roles unless a larger total is given.
     *
     * @param  array  $employeeRoles
     * @param  int|null  $totalEntries
     * @return array
     */
    protected function ehealthEmployeeRoleList(array $employeeRoles, ?int $totalEntries = null): array
    {
        $totalEntries ??= count($employeeRoles);

        return [
            'data' => $employeeRoles,
            'paging' => [
                'page_number' => 1,
                'page_size' => 50,
                'total_entries' => $totalEntries,
                'total_pages' => max(1, (int) ceil($totalEntries / 50)),
            ],
        ];
    }

    /**
     * The stored role in the shape eHealth returns it, unless overridden.
     *
     * @param  EmployeeRole  $employeeRole
     * @param  array  $overrides
     * @return array
     */
    protected function ehealthStoredEmployeeRole(EmployeeRole $employeeRole, array $overrides = []): array
    {
        return $this->ehealthEmployeeRole(
            $employeeRole->employee,
            $employeeRole->healthcareService,
            ['id' => $employeeRole->uuid, ...$overrides],
        );
    }
}
