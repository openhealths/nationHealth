<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Status;
use App\Enums\User\Role;
use App\Models\Employee\Employee;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class EmployeePolicy
{
    public function viewAny(User $user): Response
    {
        return ($user->can('employee:read') || $user->hasElevatedEmployeeRole())
            ? Response::allow()
            : Response::deny(__('employees.policy.view_any_denied'));
    }

    public function view(User $user, Employee $employee): Response
    {
        if ((int) $employee->legalEntityId !== (int) legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        return ($user->can('employee:details') || $user->hasElevatedEmployeeRole())
            ? Response::allow()
            : Response::deny(__('employees.policy.view_denied'));
    }

    public function update(User $user, Employee $employee): Response
    {
        // 1. Verification of affiliation with the current institution
        if ((int) $employee->legalEntityId !== (int) legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        // 2. Prohibition of editing the owner of the establishment
        if ($employee->employeeType === Role::OWNER->value) {
            return Response::deny(__('employees.policy.owner_no_edit'));
        }

        // 3. Check if there is a connection with the user (user_id)
        if (is_null($employee->userId) && !$user->hasElevatedEmployeeRole()) {
            return Response::deny(__('employees.policy.no_user_linked'));
        }

        // 4.Status check — TZ 3.23.1.7 only APPROVED employees may be updated
        if ($employee->status !== Status::APPROVED) {
            return Response::deny(__('employees.policy.not_approved_no_edit'));
        }

        // 5. Checking the access rights of the current user (ACL)
        return ($user->can('employee:write') || $user->hasElevatedEmployeeRole())
            ? Response::allow()
            : Response::deny(__('employees.policy.update_denied'));
    }

    public function deactivate(User $user, Employee $employee): Response
    {
        if ((int) $employee->legalEntityId !== (int) legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        if ($employee->status !== Status::APPROVED) {
            return Response::deny(__('employees.policy.deactivate_denied'));
        }

        if (in_array($employee->employeeType, [Role::OWNER->value, Role::PHARMACY_OWNER->value], true)) {
            return Response::deny(__('employees.policy.deactivate_owner_denied'));
        }

        return ($user->can('employee:deactivate') || $user->hasElevatedEmployeeRole())
            ? Response::allow()
            : Response::deny(__('employees.policy.deactivate_denied'));
    }

    /**
     * Determine whether the user can sync the employee with eHealth.
     * This allows users with 'employee:read' permission only to sync employees
     * (read an employees data from eHealth and save it to MIS database).
     */
    public function sync(User $user): Response
    {
        return $user->can('employee:read')
            ? Response::allow()
            : Response::deny(__('employees.policy.sync_denied'));
    }

    /**
     * Determine whether the user can sync the employee with eHealth.
     * Requires the eHealth uuid of the position, but no local user, party or employee request.
     */
    public function syncEmployee(User $user, Employee $employee): Response
    {
        // 1. Verification of affiliation with the current institution
        if ((int) $employee->legalEntityId !== (int) legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        if (blank($employee->uuid)) {
            return Response::deny(__('employees.policy.sync_missing_uuid'));
        }

        // 2. PERMISSIONS
        return $user->can('employee:read')
            ? Response::allow()
            : Response::deny(__('employees.policy.sync_denied'));
    }
}
