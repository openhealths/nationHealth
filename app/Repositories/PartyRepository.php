<?php

namespace App\Repositories;

use App\Models\User;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\Relations\PartyVerificationDetail;
use App\Dto\Party\Verification as VerificationData;
use App\Dto\Party\VerificationDetail as VerificationDetailData;
use Illuminate\Support\Collection;
use App\Models\Employee\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

class PartyRepository
{
    public function syncUserEmployeesAndRoles(Party $party, LegalEntity $legalEntity): void
    {
        $isLegalEntityCanBeReorganized = $legalEntity->type->name  === LegalEntity::TYPE_PRIMARY_CARE || $legalEntity->type->name === LegalEntity::TYPE_OUTPATIENT;

        $partyEmployees = Employee::getEmployeesForParty(legalEntityId: $legalEntity->id, partyId: $party->id)->get();

        if ($legalEntity->status === Status::REORGANIZED->value) {
            $reorganizedEmployees = Employee::getEmployeesForParty(legalEntityId: $legalEntity->id, partyId: $party->id, status: Status::REORGANIZED)->get();

            $partyEmployees = $partyEmployees->merge($reorganizedEmployees)->unique('id')->values();
        }

        // Get all employee-user relations from pivot table for the legal entity to compare with the new candidates we want to sync later
        $pivotEmployeeUsers = $this->getPivotEmployeeUsers($legalEntity->id);

        if ($partyEmployees->isEmpty()) {
            return;
        }

        $employeesWithUser = $partyEmployees->filter(fn(Employee $employee) => $employee->user_id !== null);

        // Get all users that are linked to the party through employees with user_id or through employee_users pivot
        $partyUsers = User::allRelated($party->id, $legalEntity->id)->get();

        if ($partyUsers->isEmpty()) {
            return;
        }

        $employeesToSync = [];
        $employeesToDelete = [];
        $employeesCandidatesToSync = [];
        $usersToSync = $partyUsers->pluck('id')->all();

        $guards = collect(array_keys((array) config('auth.guards')))->values();
        $savedGuard = Auth::getDefaultDriver();
        $loginedRole = Session::get('single_role_login');

        // REORGANIZATION_OWNER is an access role; the underlying employee remains OWNER.
        $loginedEmployeeType = $loginedRole === Role::REORGANIZATION_OWNER->value
            ? Role::OWNER->value
            : $loginedRole;

        $loginedEmployee = $loginedEmployeeType
            ? $partyEmployees->first(fn (Employee $employee) => $employee->employeeType === $loginedEmployeeType
                && ($loginedEmployeeType !== Role::OWNER->value || $employee->userId === Auth::id()))
            : null;

        setPermissionsTeamId($legalEntity->id);

        // Get the right data structure to perform sync
        foreach ($partyUsers as $user) {
            if ($user->insertedAt === null) {
                continue;
            }

            // Only pair this user with employees inserted on/after their own registration:
            // older users pick up newer party employees automatically, but a newly created
            // user must not retroactively gain access to employees that predate them.
            // OWNER employees are exempt from this sharing entirely: they must only ever be
            // paired with the user_id actually attached to that OWNER employee record.
            $employeesFiltered = $employeesWithUser->filter(fn(Employee $employee) => $employee->employeeType === Role::OWNER->value
                ? $employee->user_id === $user->id
                : $employee->isCreatedAtOrAfter($user->insertedAt));

            $employeesCandidatesToSync = array_merge($employeesCandidatesToSync, $employeesFiltered->map(fn(Employee $employee) => ['employee_id' => $employee->id, 'user_id' => $user->id])->all());

            // Current Roles for the $user
            $oldRoles = $user->loadMissing('roles')->roles;

            // Get all suitable roles based on the employee types of the user's party employees,
            // limited the same way (older users inherit newer employees' roles, not vice versa).
            // OWNER access belongs only to its employee's user, without sharing across party users.
            $availRoles = $partyEmployees->filter(fn(Employee $employee) => $employee->employeeType === Role::OWNER->value
                ? $employee->userId === $user->id
                : $employee->isCreatedAtOrAfter($user->insertedAt))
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
                        fn (int $userId): array => ['employee_id' => $loginedEmployee->id, 'user_id' => $userId],
                        array_column(array_filter($pivotEmployeeUsers, fn (array $puser): bool => $puser['employee_id'] === $loginedEmployee->id
                            && ($loginedEmployeeType !== Role::OWNER->value || $puser['user_id'] === $user->id)), 'user_id')
                    )
                );

                $newRoles = array_unique(array_merge($newRoles, [$loginedRole]));

                // Preserve the alias when the logged-in OWNER changed email.
                if ($loginedRole === Role::OWNER->value) {
                    $newRoles = array_unique(array_merge($newRoles, [Role::REORGANIZATION_OWNER->value]));
                }
            }

            if (empty($newRoles)) {
                continue;
            }

            $user->unsetRelation('roles')->unsetRelation('permissions');

            foreach ($guards as $guard) {
                $rolesToAssign = array_values(array_diff(
                    $newRoles,
                    $oldRoles->where('guard_name', $guard)->pluck('name')->all()
                ));

                if (empty($rolesToAssign)) {
                    continue;
                }

                Auth::shouldUse($guard);

                // Set all roles for the all guards that have the same name as the new roles we want to assign (depends on guard)
                $user->assignRole($rolesToAssign);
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
                    $query->orWhere(fn ($q) => $q->where('employee_id', $pair['employee_id'])->where('user_id', $pair['user_id']));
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
     * Get all existing employee-user relations from the pivot table for a given legal entity.
     *
     * Fetches employees that already have at least one associated user, then flattens
     * the result into a list of `employee_id` / `user_id` pairs for later comparison
     * during sync operations.
     *
     * @param  int   $legalEntityId
     *
     * @return array<int, array{employee_id: int, user_id: int}>
     */
    protected function getPivotEmployeeUsers(int $legalEntityId): array
    {
        // First iteration: get all employees with user_id and their users from pivot table
         $pivotEmployeeUsers = Employee::getEmployeesViaPivot($legalEntityId)->get()->map(fn(Employee $employee) => [
            'id' => $employee->id,
            'users' => $employee->users()->allRelatedIds()->all(),
        ])->toArray();

        // Second iteration: flatten the pivot data to have a list of employee_id and user_id pairs for easier syncing later
        return collect($pivotEmployeeUsers)->flatMap(fn($item) =>
                collect($item['users'])->map(fn($userId) => [
                    'employee_id'   => $item['id'],
                    'user_id' => $userId,
                ])
            )->values()->all();
    }

    /**
     * Compare sync candidates against existing pivot relations and determine which records to add or remove.
     *
     * For each user in $usersToSync, computes the symmetric difference between the currently
     * stored pivot pairs ($pivotEmployeeUsers) and the desired pairs ($employeesCandidatesToSync),
     * returning two lists: relations that should be inserted and relations that should be deleted.
     *
     * @param  array<int, array{employee_id: int, user_id: int}> $employeesCandidatesToSync  Desired employee-user pairs.
     * @param  array<int, array{employee_id: int, user_id: int}> $pivotEmployeeUsers         Existing employee-user pairs from the pivot table.
     * @param  array<int, int>                                   $usersToSync                IDs of users to process.
     *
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

    /**
     * Store the overall verification status of each party and its result of each registry.
     * Verifications of parties that are not stored locally are skipped; the last verification of a party wins.
     * A complete verification also removes the stored results of registries it no longer contains.
     *
     * @param  Collection<int, VerificationData>  $verifications
     * @param  bool  $isComplete  Whether each verification contains the result of every registry, as get by id and update do
     * @return void
     */
    public function syncVerifications(Collection $verifications, bool $isComplete = false): void
    {
        DB::transaction(static function () use ($verifications, $isComplete): void {
            $verifications = $verifications->keyBy('partyUuid');
            $partyIds = Party::whereIn('uuid', $verifications->keys())->pluck('id', 'uuid');
            $verifications = $verifications->only($partyIds->keys());

            $verifications->groupBy('verificationStatus')
                ->each(static fn (Collection $group, string $status) => Party::whereIn('uuid', $group->pluck('partyUuid'))
                    ->update(['verification_status' => $status]));

            $rows = $verifications->flatMap(static fn (VerificationData $data): array => array_map(
                static fn (VerificationDetailData $detail): array => [
                    ...objectMapper()->map($detail, PartyVerificationDetail::class)->getAttributes(),
                    'party_id' => $partyIds[$data->partyUuid]
                ],
                $data->details
            ))->all();

            if ($isComplete) {
                $verifications->each(static fn (VerificationData $data) => PartyVerificationDetail::where('party_id', $partyIds[$data->partyUuid])
                    ->whereNotIn('source', array_map(static fn (VerificationDetailData $detail): string => $detail->source, $data->details))
                    ->delete());
            }

            if ($rows === []) {
                return;
            }

            PartyVerificationDetail::upsert(
                $rows,
                ['party_id', 'source'],
                ['verification_status', 'verification_reason', 'verification_comment', 'result', 'status']
            );
        });
    }
}
