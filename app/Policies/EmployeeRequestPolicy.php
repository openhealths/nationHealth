<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Employee\EmployeeRequest;
use App\Models\Relations\Party;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class EmployeeRequestPolicy
{
    public function createAdditionalLogin(User $user): bool
    {
        return app()->isLocal() && $this->canManageRequests($user);
    }

    private function canManageRequests(User $user): bool
    {
        return $user->can('employee_request:write') || $user->hasElevatedEmployeeRole();
    }

    private function canViewRequests(User $user): bool
    {
        return $user->can('employee_request:read') || $user->hasElevatedEmployeeRole();
    }

    public function viewAny(User $user): Response
    {
        return $this->canViewRequests($user)
            ? Response::allow()
            : Response::deny(__('employees.policy.req.view_any_denied'));
    }

    public function view(User $user, EmployeeRequest $employeeRequest): Response
    {
        if ((int) $employeeRequest->legal_entity_id !== (int) legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        return $this->canViewRequests($user)
            ? Response::allow()
            : Response::deny(__('employees.policy.req.view_denied'));
    }

    /**
     * Allows creating an employee request for a new person or for another position of the given person.
     * A person of another legal entity gets 404.
     *
     * @param  User  $user
     * @param  Party|null  $party  Person who gets another position; null for a new person.
     * @return Response
     */
    public function create(User $user, ?Party $party = null): Response
    {
        if ($party) {
            if ($party->employees->isEmpty()) {
                return Response::deny(__('employees.policy.req.add_position_denied_for_draft'));
            }

            if (!$party->employees->contains('legal_entity_id', legalEntity()->id)) {
                return Response::denyWithStatus(404);
            }
        }

        return $this->canManageRequests($user)
            ? Response::allow()
            : Response::deny(__('employees.policy.req.create_denied'));
    }

    public function update(User $user, EmployeeRequest $employeeRequest): Response
    {
        if ((int) $employeeRequest->legal_entity_id !== (int) legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        if (!$employeeRequest->isLocalDraft()) {
            return Response::deny(__('employees.policy.req.processed_no_edit'));
        }

        return $this->canManageRequests($user)
            ? Response::allow()
            : Response::deny(__('employees.policy.req.update_denied'));
    }

    public function delete(User $user, EmployeeRequest $employeeRequest): Response
    {
        if ((int) $employeeRequest->legal_entity_id !== (int) legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        if (!$employeeRequest->isLocalDraft()) {
            return Response::deny(__('employees.policy.req.processed_no_delete'));
        }

        return $this->canManageRequests($user)
            ? Response::allow()
            : Response::deny(__('employees.policy.req.delete_denied'));
    }
}
