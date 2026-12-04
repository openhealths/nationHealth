<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\User\Role;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ConfidantPersonPolicy
{
    /**
     * Roles that create, deactivate and view confidant person relationship requests, by legal entity type. Other
     * roles and legal entity types may hold the request scopes, but don't get these actions in the application.
     *
     * @var array
     */
    protected const array REQUEST_ROLES = [
        LegalEntity::TYPE_PRIMARY_CARE => [Role::DOCTOR, Role::SPECIALIST, Role::ASSISTANT],
        LegalEntity::TYPE_OUTPATIENT => [Role::DOCTOR, Role::SPECIALIST, Role::ASSISTANT],
    ];

    /**
     * Determine whether the user can create, deactivate, approve and sign a confidant person relationship request.
     */
    public function create(User $user): Response
    {
        if ($user->cannot('confidant_person_relationship_request:write') || !$this->hasRequestRole($user)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can view the confidant person relationships of the patient.
     */
    public function view(User $user): Response
    {
        // The scope alone is held by more roles than may view the confidant persons of a patient
        if ($user->cannot('confidant_person_relationship:read')
            || !$user->hasAllowedRole([Role::DOCTOR, Role::SPECIALIST, Role::ASSISTANT])) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can view the confidant person relationship requests of the patient.
     */
    public function viewRequests(User $user): Response
    {
        if ($user->cannot('confidant_person_relationship_request:read') || !$this->hasRequestRole($user)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Whether the user holds a role that works with confidant person relationship requests in the current legal
     * entity.
     *
     * @param  User  $user
     * @return bool
     */
    protected function hasRequestRole(User $user): bool
    {
        return $user->hasAllowedRole(self::REQUEST_ROLES[legalEntity()->type->name] ?? []);
    }
}
