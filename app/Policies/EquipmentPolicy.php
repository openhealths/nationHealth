<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Equipment\Status;
use App\Enums\User\Role;
use App\Models\Equipment;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class EquipmentPolicy
{
    /**
     * Roles that may view equipment.
     *
     * @var array
     */
    private const array VIEWING_ROLES = [
        Role::OWNER,
        Role::ADMIN,
        Role::DOCTOR,
        Role::SPECIALIST,
        Role::ASSISTANT,
        Role::LABORANT,
    ];

    /**
     * User allowed to view the list of equipment
     */
    public function viewAny(User $user): Response
    {
        if ($user->cannot('equipment:read')) {
            return Response::denyWithStatus(404);
        }

        // The scope alone is held by more roles than may view equipment
        if (!$user->hasAllowedRole(self::VIEWING_ROLES)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * User allowed to view exactly that equipment.
     */
    public function view(User $user, Equipment $equipment): Response
    {
        // Should belong to the same legal entity
        if (legalEntity()->id !== $equipment->legalEntityId) {
            return Response::denyWithStatus(404);
        }

        if ($user->cannot('equipment:read')) {
            return Response::denyWithStatus(404);
        }

        // The scope alone is held by more roles than may view equipment
        if (!$user->hasAllowedRole(self::VIEWING_ROLES)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * User allowed to synchronize equipments.
     */
    public function sync(User $user, ?array $tokenScopes = null): Response
    {
        // First-login synchronization uses granted token scopes without web permissions or roles.
        if ($tokenScopes !== null) {
            return \in_array('equipment:read', $tokenScopes, true)
                ? Response::allow()
                : Response::denyWithStatus(404);
        }

        if ($user->cannot('equipment:write') && $user->cannot('equipment:read')) {
            return Response::denyWithStatus(404);
        }

        // The scopes alone are held by more roles than may view equipment
        if (!$user->hasAllowedRole(self::VIEWING_ROLES)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * User allow to create equipment
     */
    public function create(User $user): Response
    {
        if ($user->cannot('equipment:write')) {
            return Response::denyWithStatus(404);
        }

        // Only OWNER and ADMIN are allowed to create equipment
        if (!$user->hasAllowedRole([Role::OWNER, Role::ADMIN])) {
            return Response::denyWithStatus(404);
        }

        // Legal entity should exist and be active
        if (!legalEntity()->isActive) {
            return Response::denyWithStatus(404);
        }

        // Legal entity should be in one of the allowed statuses
        if (!in_array(legalEntity()->status, ['ACTIVE', 'SUSPENDED'], true)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can edit the model.
     */
    public function edit(User $user, Equipment $equipment): Response
    {
        // Should belong to the same legal entity
        if ($equipment->legalEntityId !== legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        if ($user->cannot('equipment:write')) {
            return Response::denyWithStatus(404);
        }

        // Only OWNER and ADMIN are allowed to edit equipment
        if (!$user->hasAllowedRole([Role::OWNER, Role::ADMIN])) {
            return Response::denyWithStatus(404);
        }

        // Only draft can be edited
        if ($equipment->status !== Status::DRAFT) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can delete the draft.
     */
    public function delete(User $user, Equipment $equipment): Response
    {
        // Should belong to the same legal entity
        if ($equipment->legalEntityId !== legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        if ($user->cannot('equipment:write')) {
            return Response::denyWithStatus(404);
        }

        // Only OWNER and ADMIN are allowed to delete equipment drafts
        if (!$user->hasAllowedRole([Role::OWNER, Role::ADMIN])) {
            return Response::denyWithStatus(404);
        }

        // Only draft can be deleted
        if ($equipment->status !== Status::DRAFT) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can update status.
     */
    public function updateStatus(User $user, Equipment $equipment): Response
    {
        // Should belong to the same legal entity
        if ($equipment->legalEntityId !== legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        if ($user->cannot('equipment:write')) {
            return Response::denyWithStatus(404);
        }

        // Only OWNER and ADMIN are allowed to change the equipment status
        if (!$user->hasAllowedRole([Role::OWNER, Role::ADMIN])) {
            return Response::denyWithStatus(404);
        }

        // Active equipment can become inactive or entered_in_error, inactive equipment only entered_in_error
        if (!in_array($equipment->status, [Status::ACTIVE, Status::INACTIVE], true)) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can update status.
     */
    public function updateAvailabilityStatus(User $user, Equipment $equipment): Response
    {
        // Should belong to the same legal entity
        if ($equipment->legalEntityId !== legalEntity()->id) {
            return Response::denyWithStatus(404);
        }

        if ($user->cannot('equipment:write')) {
            return Response::denyWithStatus(404);
        }

        // It is allowed to change availability status only for active equipment
        if ($equipment->status !== Status::ACTIVE) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }
}
