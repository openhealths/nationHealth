<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Status;
use App\Enums\User\Role;
use App\Models\Employee\Employee;
use App\Models\Relations\Party;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class PartyPolicy
{
    public function viewAnyVerification(User $user): Response
    {
        if (!$this->userHasTv323Role($user)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    public function viewVerification(User $user, Party $party): Response
    {
        if (!$this->partyBelongsToCurrentLegalEntity($party)) {
            return Response::denyWithStatus(404);
        }

        if (!$this->userHasTv323Role($user)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Allows editing of personal data (name, documents, phones), which is sent to eHealth as an employee request.
     *
     * - 404 without the employee_request:write permission or for a person of another legal entity.
     * - Denied for the current owner: the data is changed by editing the legal entity.
     * - Denied without an APPROVED position in the current legal entity.
     *
     * @param  User  $user
     * @param  Party  $party
     * @return Response
     */
    public function updatePersonalData(User $user, Party $party): Response
    {
        if ($user->cannot('employee_request:write') || !$this->partyBelongsToCurrentLegalEntity($party)) {
            return Response::denyWithStatus(404);
        }

        if ($party->employees()->currentOwners(legalEntity()->id)->exists()) {
            return Response::deny(__('employees.policy.owner_personal_data'));
        }

        return Employee::getEmployeesForParty(legalEntity()->id, $party->id)->exists()
            ? Response::allow()
            : Response::deny(__('employees.policy.not_approved_no_edit'));
    }

    /**
     * Allows the verification update to the TZ 3.23 roles.
     *
     * @param  User  $user
     * @param  Party|null  $party  Local party; null for a party of the legal entity known only to eHealth.
     * @return Response
     */
    public function updateVerification(User $user, ?Party $party): Response
    {
        if ($party && !$this->partyBelongsToCurrentLegalEntity($party)) {
            return Response::denyWithStatus(404);
        }

        if (!$this->userHasTv323Role($user)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * TZ 3.23 roles: OWNER, HR, ADMIN, PHARMACY_OWNER.
     * Use the same session roles as the employee registry for eHealth users.
     * Outside eHealth, keep the employee_type / Spatie hasRole checks for
     * contexts where Spatie's Permission model lacks the legal entity type relation.
     *
     * @param  User  $user
     * @return bool
     */
    protected function userHasTv323Role(User $user): bool
    {
        if ($user->currentEHealthScopes() !== null) {
            return $user->hasElevatedEmployeeRole();
        }

        $roles = [
            Role::ADMIN->value,
            Role::HR->value,
            Role::OWNER->value,
            Role::PHARMACY_OWNER->value,
        ];

        if ($user->hasRole($roles)) {
            return true;
        }

        $legalEntity = legalEntity();

        if ($legalEntity === null) {
            return false;
        }

        return $user->employees()
            ->where('legal_entity_id', $legalEntity->id)
            ->whereIn('employee_type', $roles)
            ->where('status', Status::APPROVED->value)
            ->exists();
    }

    private function partyBelongsToCurrentLegalEntity(Party $party): bool
    {
        $legalEntity = legalEntity();

        if ($legalEntity === null) {
            return false;
        }

        return $party->employees()
            ->where('legal_entity_id', $legalEntity->id)
            ->exists();
    }
}
