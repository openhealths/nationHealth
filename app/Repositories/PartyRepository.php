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
     * Revoke stale OWNER access even when an account is linked only to ended positions.
     * Preserve OWNER access supported by an active position anywhere in the legal entity.
     *
     * @param  Party  $party
     * @param  LegalEntity  $legalEntity
     * @return void
     */
    public function syncUserEmployeesAndRoles(Party $party, LegalEntity $legalEntity): void
    {
        $isLegalEntityCanBeReorganized = $legalEntity->type->name === LegalEntity::TYPE_PRIMARY_CARE || $legalEntity->type->name === LegalEntity::TYPE_OUTPATIENT;

        $partyEmployees = Employee::forParty($party->id)->whereLegalEntityId($legalEntity->id)->active($legalEntity)->get();

        $employeesWithUser = $partyEmployees->filter(fn(Employee $employee) => $employee->user_id !== null);

        // Accounts with approved or reorganized positions can receive roles and links from active positions.
        $partyUsers = User::allRelated($party->id, $legalEntity->id)->get();

        // Include historical links through both user_id and employee_users for revocation and link removal.
        $formerUsers = $party->usersWithEmployeeInLegalEntity($legalEntity->id)->diff($partyUsers);

        if ($partyUsers->isEmpty() && $formerUsers->isEmpty()) {
            return;
        }

        $employeesToSync = [];
        $employeesToDelete = [];
        $employeesCandidatesToSync = [];
        $usersToSync = $partyUsers->modelKeys();

        $guards = activeGuards();
        $savedGuard = Auth::getDefaultDriver();
        $loginedRole = Session::get('single_role_login');

        // REORGANIZATION_OWNER is an access role; the underlying employee remains OWNER.
        $loginedEmployeeType = $loginedRole === Role::REORGANIZATION_OWNER->value
            ? Role::OWNER->value
            : $loginedRole;

        // Prefer the position linked during this login over another employee with the same role.
        $loginedEmployee = $loginedEmployeeType
            ? $partyEmployees->sortByDesc(fn(Employee $employee) => $employee->userId === Auth::id())
                ->first(fn(Employee $employee) => $employee->employeeType === $loginedEmployeeType
                && ($loginedEmployeeType !== Role::OWNER->value || $employee->userId === Auth::id()))
            : null;

        setPermissionsTeamId($legalEntity->id);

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
            if ($user->insertedAt === null) {
                continue;
            }

            // Always pair this user with employees directly attached through user_id.
            // Older users also pick up newer party employees automatically, but a newly created
            // user must not retroactively inherit other employees that predate them.
            // OWNER employees are exempt from this sharing entirely: they must only ever be
            // paired with the user_id actually attached to that OWNER employee record.
            $employeesFiltered = $employeesWithUser->filter(fn(Employee $employee) => $employee->userId === $user->id
                || ($employee->employeeType !== Role::OWNER->value && $employee->isCreatedAtOrAfter($user->insertedAt)));

            $employeesCandidatesToSync = array_merge($employeesCandidatesToSync, $employeesFiltered->map(fn(Employee $employee) => ['employee_id' => $employee->id, 'user_id' => $user->id])->all());

            // Current Roles for the $user
            $oldRoles = $user->loadMissing('roles')->roles;

            // Get all suitable roles based on the employee types of the user's party employees,
            // including direct positions and limiting inherited roles by the user's registration date.
            // OWNER access belongs only to its employee's user, without sharing across party users.
            $availRoles = $partyEmployees->filter(fn(Employee $employee) => $employee->userId === $user->id
                || ($employee->employeeType !== Role::OWNER->value && $employee->isCreatedAtOrAfter($user->insertedAt)))
                ->map(fn(Employee $employee) => $employee->employeeType)
                ->unique()
                ->values()
                ->all();

            if (\in_array(Role::OWNER->value, $availRoles) && $isLegalEntityCanBeReorganized) {
                $availRoles[] = Role::REORGANIZATION_OWNER->value;
            }

            // Check which roles are missing separately for each guard below.
            $newRoles = $availRoles;

            // Check if the user has an more than one employee with $loginedRole role in the same party.
            // If so, include the $loginedRole's role from the party to ensure proper access for users with multiple $loginedRole employees in the same party
            // NOTE: this case is possible when data of existent employee has been modified with changed an email.
            // Changing email causes to create a new user with the same email and assign the employee to this new user,
            // but the old user still exists with the old employee and role.
            if ($loginedEmployee && $user->id === Auth::id()) {

                // This need to save the pivot table data when the employee has been modified with changed email, (employee record has new 'user_id' value)
                // so the new user is created and assigned to the employee, but the old user still exists with the old employee and role.
                $employeesCandidatesToSync = array_merge(
                    $employeesCandidatesToSync,
                    [['employee_id' => $loginedEmployee->id, 'user_id' => $user->id]],
                    array_map(
                        fn(int $userId): array => ['employee_id' => $loginedEmployee->id, 'user_id' => $userId],
                        array_column(array_filter($pivotEmployeeUsers, fn(array $puser): bool => $puser['employee_id'] === $loginedEmployee->id
                            && ($loginedEmployeeType !== Role::OWNER->value || $puser['user_id'] === $user->id)), 'user_id'),
                    ),
                );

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

            // Remove OWNER access after the active position ends or moves to another account.
            if (!\in_array(Role::OWNER->value, $newRoles, true)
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
            DB::table('employee_users')->where(function ($query) use ($employeesToDelete) {
                foreach ($employeesToDelete as $pair) {
                    $query->orWhere(fn($q) => $q->where('employee_id', $pair['employee_id'])->where('user_id', $pair['user_id']));
                }
            })->delete();
        }

        // Perform the actual sync: add new relations
        if (!empty($employeesToSync)) {
            DB::table('employee_users')->upsert($employeesToSync, ['employee_id', 'user_id']);
        }

        Auth::shouldUse($savedGuard);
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
