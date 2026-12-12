<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\User\Role;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

class PartyRepository
{
    /**
     * Synchronize employee links and roles from the party's active positions in the legal entity.
     * Use the same eligible positions for role inheritance and employee links, including single-role login.
     * Include ended positions when checking which staff roles to revoke.
     * Revoke stale OWNER access even when an account is linked only to ended positions.
     * Preserve OWNER access supported by an active position anywhere in the legal entity.
     * Keep existing links to active positions directly assigned to the account under another party.
     * Use the original login user throughout the sync and restore the guard and permissions team on exit.
     *
     * @param  Party  $party
     * @param  LegalEntity  $legalEntity
     * @return void
     */
    public function syncUserEmployeesAndRoles(Party $party, LegalEntity $legalEntity): void
    {
        $type = $legalEntity->loadMissing('type')->type->name;
        $isLegalEntityCanBeReorganized = \in_array($type, [LegalEntity::TYPE_PRIMARY_CARE, LegalEntity::TYPE_OUTPATIENT], true);

        $positions = Employee::forParty($party->id)->whereLegalEntityId($legalEntity->id);
        $partyEmployees = (clone $positions)->active($legalEntity)->get();

        $staffTypes = $positions
            ->whereNotIn('employee_type', [Role::OWNER->value, Role::REORGANIZATION_OWNER->value])
            ->distinct()
            ->pluck('employee_type')
            ->filter()
            ->values()
            ->all();

        // Accounts with approved or reorganized positions can receive roles and links from active positions.
        $partyUsers = User::allRelated($party->id, $legalEntity->id)->get();

        // Include historical links through both user_id and employee_users for revocation and link removal.
        $formerUsers = $party->usersWithEmployeeInLegalEntity($legalEntity->id)->diff($partyUsers);

        if ($partyUsers->isEmpty() && $formerUsers->isEmpty() && $staffTypes === []) {
            return;
        }

        $employeesToSync = [];
        $employeesToDelete = [];
        $employeesCandidatesToSync = [];
        $usersToSync = $partyUsers->modelKeys();

        $guards = activeGuards();

        $savedGuard = Auth::getDefaultDriver();
        $savedTeamId = getPermissionsTeamId();
        $loginUserId = Auth::id();

        $loginedRole = Session::get('single_role_login');

        // REORGANIZATION_OWNER is an access role; the underlying employee remains OWNER.
        $loginedEmployeeType = $loginedRole === Role::REORGANIZATION_OWNER->value
            ? Role::OWNER->value
            : $loginedRole;

        try {
            setPermissionsTeamId($legalEntity->id);

            // Earlier syncs could detach an ineligible position without removing the inherited role.
            // Accounts with no remaining link may lose stale access but cannot receive new roles.
            if ($staffTypes !== []) {
                $unlinked = $party
                    ->users()
                    ->whereKeyNot($partyUsers->modelKeys())
                    ->whereHas('roles', fn ($roles) => $roles->whereIn('name', $staffTypes)->whereIn('guard_name', $guards))
                    ->with('roles')
                    ->get();

                foreach ($unlinked as $user) {
                    $this->revokeIneligibleStaffRoles($user, $legalEntity, $staffTypes);
                }
            }

            foreach ($formerUsers as $user) {
                // Keep the historical link so a later sync can revisit this account after the invitation is resolved.
                if ($this->isPendingOwnerAccess($user, $legalEntity->id)) {
                    continue;
                }

                // Does nothing if the user has neither OWNER nor REORGANIZATION_OWNER roles.
                if (!Employee::activeOwnerForUser($user->id, $legalEntity)->exists()) {
                    $user->revokeOwnerAccess();
                }

                $usersToSync[] = $user->id;
            }

            // Get the relevant employee-user relations in this legal entity to compare with the new candidates later.
            $pivotEmployeeUsers = $this->getPivotEmployeeUsers($legalEntity->id, $party->id, $usersToSync);

            // Get the right data structure to perform sync
            foreach ($partyUsers as $user) {
                // Accounts without a registration date cannot receive new access, but stale roles still need removal.
                // Always pair a registered user with employees directly attached through user_id.
                // Older users also pick up newer party employees automatically, but a newly created
                // user must not retroactively inherit other employees that predate them.
                // OWNER employees are exempt from this sharing entirely: they must only ever be
                // paired with the user_id actually attached to that OWNER employee record.
                $eligible = $partyEmployees->filter(fn (Employee $employee) => $user->insertedAt !== null
                    && ($employee->userId === $user->id
                        || ($employee->employeeType !== Role::OWNER->value && $employee->isCreatedAtOrAfter($user->insertedAt))));

                foreach ($eligible->whereNotNull('user_id') as $employee) {
                    $employeesCandidatesToSync[] = ['employee_id' => $employee->id, 'user_id' => $user->id];
                }

                // Current Roles for the $user
                $oldRoles = $user->loadMissing('roles')->roles;

                // Get all suitable roles based on the employee types of the user's party employees,
                // including direct positions and limiting inherited roles by the user's registration date.
                // OWNER access belongs only to its employee's user, without sharing across party users.
                $availRoles = $eligible
                    ->map(fn(Employee $employee) => $employee->employeeType)
                    ->unique()
                    ->values()
                    ->all();

                if (\in_array(Role::OWNER->value, $availRoles) && $isLegalEntityCanBeReorganized) {
                    $availRoles[] = Role::REORGANIZATION_OWNER->value;
                }

                // Check which roles are missing separately for each guard below.
                $newRoles = $availRoles;

                // Prefer the position linked during this login over another employee with the same role.
                // After an email change the old account may still have the same role through another position.
                // Preserve the login link only if the selected position is eligible for this account.
                $loginedEmployee = $loginedRole && $user->id === $loginUserId
                    ? $eligible->sortByDesc(fn (Employee $employee) => $employee->userId === $loginUserId)
                        ->firstWhere('employee_type', $loginedEmployeeType)
                    : null;

                if ($loginedEmployee) {
                    $employeesCandidatesToSync[] = ['employee_id' => $loginedEmployee->id, 'user_id' => $user->id];

                    $newRoles = array_unique(array_merge($newRoles, [$loginedRole]));

                    // Preserve the alias when the logged-in OWNER changed email.
                    if ($loginedRole === Role::OWNER->value) {
                        $newRoles = array_unique(array_merge($newRoles, [Role::REORGANIZATION_OWNER->value]));
                    }
                }

                foreach ($guards as $guard) {
                    $rolesToAssign = array_values(array_diff(
                        $newRoles,
                        $oldRoles->where('guard_name', $guard)->pluck('name')->all(),
                    ));

                    if (empty($rolesToAssign)) {
                        continue;
                    }

                    Auth::shouldUse($guard);

                    // Set all roles for the all guards that have the same name as the new roles we want to assign (depends on guard)
                    $user->assignRole($rolesToAssign);
                }

                $this->revokeIneligibleStaffRoles($user, $legalEntity, array_diff($staffTypes, $newRoles));

                // Remove OWNER access after the active position ends or moves to another account.
                if (!\in_array(Role::OWNER->value, $newRoles, true)
                    && $oldRoles->whereIn('name', [Role::OWNER->value, Role::REORGANIZATION_OWNER->value])->isNotEmpty()
                    && !Employee::activeOwnerForUser($user->id, $legalEntity)->exists()
                    && !$this->isPendingOwnerAccess($user, $legalEntity->id)) {
                    $user->revokeOwnerAccess();
                }
            }

            // Get the right data structure to perform sync
            [
                'employeesToDelete' => $employeesToDelete,
                'employeesToSync' => $employeesToSync,
            ] = $this->filterEmployeesSyncData($employeesCandidatesToSync, $pivotEmployeeUsers, $usersToSync);

            // Perform the actual sync: delete removed relations
            if (!empty($employeesToDelete)) {
                // Only this party supplied candidates. Check other parties' direct links at deletion time.
                $activeDirectPosition = Employee::active($legalEntity)
                    ->whereLegalEntityId($legalEntity->id)
                    ->where('party_id', '<>', $party->id)
                    ->whereColumn('employees.id', 'employee_users.employee_id')
                    ->whereColumn('employees.user_id', 'employee_users.user_id');

                DB::table('employee_users')->where(function ($query) use ($employeesToDelete) {
                    foreach ($employeesToDelete as $pair) {
                        $query->orWhere(fn($q) => $q->where('employee_id', $pair['employee_id'])->where('user_id', $pair['user_id']));
                    }
                })->whereNotExists($activeDirectPosition)->delete();
            }

            // Perform the actual sync: add new relations
            if (!empty($employeesToSync)) {
                DB::table('employee_users')->upsert($employeesToSync, ['employee_id', 'user_id']);
            }
        } finally {
            Auth::shouldUse($savedGuard);
            setPermissionsTeamId($savedTeamId);
        }
    }

    /**
     * Remove only roles from this party's positions that the account cannot inherit.
     * A direct position elsewhere in the same legal entity can still support the role.
     *
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @param  array<int, string>  $ineligibleTypes
     * @return void
     */
    protected function revokeIneligibleStaffRoles(User $user, LegalEntity $legalEntity, array $ineligibleTypes): void
    {
        if ($ineligibleTypes === []) {
            return;
        }

        $obsolete = $user
            ->loadMissing('roles')
            ->roles
            ->whereIn('guard_name', activeGuards())
            ->whereIn('name', $ineligibleTypes)
            ->pluck('name')
            ->unique();

        if ($obsolete->isEmpty()) {
            return;
        }

        $direct = Employee::whereLegalEntityId($legalEntity->id)
            ->whereUserId($user->id)
            ->active($legalEntity)
            ->whereIn('employee_type', $obsolete)
            ->pluck('employee_type');

        $user->revokeEmployeeRoles($obsolete->diff($direct)
            ->values()
            ->all());
    }

    /**
     * Determine whether a submitted OWNER invitation still supports the account's login roles.
     *
     * @param  User  $user
     * @param  int  $legalEntityId
     * @return bool
     */
    protected function isPendingOwnerAccess(User $user, int $legalEntityId): bool
    {
        return $user->loadMissing('roles')->roles->whereIn('name', [Role::OWNER->value, Role::REORGANIZATION_OWNER->value])->isNotEmpty()
            && Repository::employee()->isPendingOwnerRequest($user, $legalEntityId);
    }

    /**
     * Get existing employee-user relations for this party and its users in the given legal entity.
     *
     * Fetches the pivot pairs together for later comparison during sync operations.
     * Include this party's employees to preserve links during single-role login, and all
     * links of its users in the legal entity so obsolete links to other parties can be removed.
     *
     * @param  int  $legalEntityId
     * @param  int  $partyId
     * @param  list<int>  $userIds
     * @return array<int, array{employee_id: int, user_id: int}>
     */
    protected function getPivotEmployeeUsers(int $legalEntityId, int $partyId, array $userIds): array
    {
        // Fetch employees and their user links together from the pivot table.
        $pivotEmployeeUsers = DB::table('employee_users')
            ->join('employees', 'employees.id', '=', 'employee_users.employee_id')
            ->where('employees.legal_entity_id', $legalEntityId)
            ->where(fn(Builder $query) => $query->where('employees.party_id', $partyId)
                ->orWhereIn('employee_users.user_id', $userIds))
            ->get(['employee_users.employee_id', 'employee_users.user_id']);

        // Return employee_id / user_id pairs for easier comparison during synchronization.
        return $pivotEmployeeUsers->map(fn(object $pair): array => [
            'employee_id' => (int) $pair->employee_id,
            'user_id' => (int) $pair->user_id,
        ])->all();
    }

    /**
     * Compare sync candidates against existing pivot relations and determine which records to add or remove.
     *
     * For each user in $usersToSync, computes the symmetric difference between the currently
     * stored pivot pairs ($pivotEmployeeUsers) and the desired pairs ($employeesCandidatesToSync),
     * returning two lists: relations that should be inserted and relations that should be deleted.
     *
     * @param  array<int, array{employee_id: int, user_id: int}>  $employeesCandidatesToSync  Desired employee-user pairs.
     * @param  array<int, array{employee_id: int, user_id: int}>  $pivotEmployeeUsers  Existing employee-user pairs from the pivot table.
     * @param  array<int, int>  $usersToSync  IDs of users to process.
     * @return array{employeesToDelete: array<int, array{employee_id: int, user_id: int}>, employeesToSync: array<int, array{employee_id: int, user_id: int}>}
     */
    protected function filterEmployeesSyncData(array $employeesCandidatesToSync, array $pivotEmployeeUsers, array $usersToSync): array
    {
        $employeesToDelete = [];
        $employeesToSync = [];

        // Deduplicate before insert
        $employeesCandidatesToSync = collect($employeesCandidatesToSync)
            ->unique(fn($item) => $item['employee_id'] . '_' . $item['user_id'])
            ->values()
            ->all();

        foreach ($usersToSync as $userId) {
            $pivotEmployee = collect($pivotEmployeeUsers)->filter(fn($item) => $item['user_id'] === $userId)->pluck('employee_id')->all();
            $candidate = collect($employeesCandidatesToSync)->filter(fn($item) => $item['user_id'] === $userId)->pluck('employee_id')->all();

            // Values in pivotEmployee but not in candidate
            $employeesToRemove = array_diff($pivotEmployee, $candidate);

            // Values in candidate but not in pivotEmployee
            $employeesToAdd = array_diff($candidate, $pivotEmployee);

            // Skip if nothing to sync for the user
            if (empty($employeesToRemove) && empty($employeesToAdd)) {
                continue;
            }

            foreach ($employeesToRemove as $employeeId) {
                $employeesToDelete[] = ['employee_id' => $employeeId, 'user_id' => $userId];
            }

            foreach ($employeesToAdd as $employeeId) {
                $employeesToSync[] = ['employee_id' => $employeeId, 'user_id' => $userId];
            }
        }

        return [
            'employeesToDelete' => $employeesToDelete,
            'employeesToSync' => $employeesToSync,
        ];
    }
}
