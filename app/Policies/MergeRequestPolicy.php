<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\User\Role;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class MergeRequestPolicy
{
    /**
     * Roles that merge the records of a preperson into an identified patient, by legal entity type. Other roles and
     * legal entity types may hold the merge request scopes, but don't get these actions in the application.
     *
     * @var array
     */
    protected const array ALLOWED_ROLES = [
        LegalEntity::TYPE_OUTPATIENT => [Role::SPECIALIST],
        LegalEntity::TYPE_EMERGENCY => [Role::SPECIALIST],
        LegalEntity::TYPE_PRIMARY_CARE => [Role::DOCTOR],
    ];

    /**
     * Determine whether the user can create and process a merge request. Creating, approving, resending the OTP,
     * rejecting and signing a merge request are all guarded by the same eHealth scope.
     */
    public function create(User $user): Response
    {
        if ($user->cannot('merge_request:write') || !$this->hasAllowedRole($user)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can sign a merge request. eHealth guards signing with a dedicated scope.
     */
    public function sign(User $user): Response
    {
        if ($user->cannot('merge_request:sign') || !$this->hasAllowedRole($user)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Whether the user holds a role that merges records in the current legal entity.
     *
     * @param  User  $user
     * @return bool
     */
    protected function hasAllowedRole(User $user): bool
    {
        return $user->hasAllowedRole(self::ALLOWED_ROLES[legalEntity()->type->name] ?? []);
    }
}
