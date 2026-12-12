<?php

namespace App\Listeners;

use App\Core\Arr;
use App\Models\User;
use RuntimeException;
use App\Enums\Status;
use App\Enums\JobStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\User\Role;
use App\Events\EHealthUserLogin;
use App\Classes\eHealth\EHealth;
use App\Repositories\Repository;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Services\Employee\EmployeeRequestProcessor;
use App\Models\Role as RoleModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthConnectionException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

class OwnerNewReplace
{
    protected const int DISCOVERY_TIMEOUT_SECONDS = 3;

    /**
     * Reconcile the current owner after eHealth login. Reading an employee does not prove ownership.
     * Take confirmed transfers into account and warn when no local approved request confirms the account change.
     *
     * @param  EHealthUserLogin  $event
     * @return void
     * @throws RuntimeException|ValidationException
     */
    public function handle(EHealthUserLogin $event): void
    {
        $legalEntityId = $event->legalEntity->id;

        // This need to be user with roles and permissions loaded
        setPermissionsTeamId($legalEntityId);

        Auth::shouldUse($event->guard);

        $user = $event->user->load('roles', 'permissions', 'party');

        $role = session('single_role_login');

        if ($role !== null && $role !== Role::OWNER->value) {
            return;
        }

        // permissions() intersects role_has_permissions with legal_entity_type_permissions for the current team (set via setPermissionsTeamId above)
        $ownerScopes = RoleModel::where('name', Role::OWNER->value)
            ->where('guard_name', 'ehealth')
            ->first()
            ?->permissions()
            ->pluck('name')
            ->all() ?? [];

        if (empty($ownerScopes)) {
            return;
        }

        // Combined logins must carry all OWNER scopes to claim a position without an account link.
        $hasOwnerScopes = !array_diff($ownerScopes, $event->scopes);

        if (!$hasOwnerScopes && ($role !== null
            || $user->hasRole(Role::OWNER->value, $event->guard)
            || !$user->party?->uuid
            || !$user->uuid || $user->uuid !== $event->authUserUUID
            || array_diff(['employee:read', 'employee:details'], $event->scopes))
        ) {
            return;
        }

        $newOwnerDetails = $this->currentOwnerDetails($event, $hasOwnerScopes);

        if (!$newOwnerDetails) {
            return;
        }

        // A different party may have other roles in a combined login; never assign it the OWNER employee.
        if ($user->party?->uuid && $user->party->uuid !== $newOwnerDetails['party']['uuid']) {
            if ($role === Role::OWNER->value) {
                throw new RuntimeException(__('auth.login.error.owner_replacement.new_owner_party_not_found'));
            }

            return;
        }

        // ===================================================================================
        // Create missed OWNER
        // ===================================================================================

        $partyData = $newOwnerDetails['party'] ?? null;
        $phonesData = $partyData ['phones'] ?? null;
        $documentsData = $partyData ['documents'] ?? null;

        data_forget($newOwnerDetails, 'party');
        data_forget($newOwnerDetails, 'doctor');
        data_forget($newOwnerDetails, 'division');
        data_forget($partyData, 'phones');
        data_forget($partyData, 'documents');

        // The queued edit listener may not have run yet. Never wait for eHealth under the employee lock.
        $decision = $hasOwnerScopes ? $this->ownerEmailDecision($event, $newOwnerDetails['uuid']) : null;

        $applied = DB::transaction(function () use (
            $user, $newOwnerDetails, $event, $partyData, $phonesData, $documentsData, $legalEntityId, $hasOwnerScopes, $role, $decision
        ): bool {
            $employee = Employee::whereUuid($newOwnerDetails['uuid'])->lockForUpdate()->first();

            if (!$hasOwnerScopes) {
                // Several accounts can share a party. Restoring OWNER with incomplete scopes
                // requires an active, approved OWNER position directly linked to this account.
                if (!$employee?->userId) {
                    session()->flash('owner_login_notice', __('auth.login.confirm_owner'));

                    return false;
                }

                if ($employee->userId !== $user->id
                    || $employee->partyId !== $user->partyId
                    || $employee->legalEntityId !== $legalEntityId
                    || $employee->employeeType !== Role::OWNER->value
                    || !$employee->isActive
                    || $employee->status !== Status::APPROVED
                ) {
                    return false;
                }
            } elseif ($employee && $employee->userId !== $user->id) {
                $repository = Repository::employee();

                $pending = $this->pendingOwnerEdit($event, $employee->uuid);

                if ($pending && $decision && $pending->uuid === $decision['uuid']) {
                    $decision['start_date'] ??= $newOwnerDetails['start_date'] ?? $employee->getRawOriginal('start_date');
                    app(EmployeeRequestProcessor::class)->applyApprovedRequest($pending, $decision);
                }

                $approvedRequest = $repository->latestApprovedRequestsForLogin($event->legalEntity, [$employee->id])->get($employee->id);

                // A local invitation must never use the fallback for an external email change.
                if (($pending && $approvedRequest?->id !== $pending->id)
                    || !$repository->isOwnerLoginAllowed($employee, $user, $approvedRequest)
                ) {
                    $staffRoles = $user->roles
                        ->where('guard_name', $event->guard)
                        ->whereNotIn('name', [Role::OWNER->value, Role::REORGANIZATION_OWNER->value]);

                    if ($role === Role::OWNER->value || $staffRoles->isEmpty()) {
                        throw new RuntimeException(__('auth.login.error.owner_account_changed'));
                    }

                    // Combined login may still use unrelated staff positions.
                    return false;
                }

                if ($employee->userId !== null && $approvedRequest?->email !== $user->email) {
                    session()->flash('owner_login_warning', __('auth.login.external_owner_email'));
                }
            }

            $oldOwners = Employee::activeOwners($legalEntityId)
                ->get()
                ->reject(fn ($owner) => $owner->uuid === $newOwnerDetails['uuid']);

            $newEmployee = Employee::updateOrCreate(
                        ['uuid' => $newOwnerDetails['uuid']],
                        array_merge($newOwnerDetails, [
                            'legal_entity_id' => $legalEntityId,
                            'legal_entity_uuid' => $event->legalEntity->uuid,
                            'user_id' => $user->id
                        ])
                    );

            if ($employee?->userId && $employee->userId !== $user->id) {
                Repository::employee()->revokePreviousOwnerAccessIfNeeded($newEmployee, $employee->userId);
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            data_fill($newOwnerDetails, 'party', $partyData);
            data_fill($newOwnerDetails, 'phones', $phonesData);
            data_fill($newOwnerDetails, 'documents', $documentsData);

            Repository::employee()->updateDetails(
                $newEmployee,
                $newOwnerDetails['party'],
                $newOwnerDetails['documents'],
                $newOwnerDetails['phones'],
                $newOwnerDetails['educations'] ?? null,
                $newOwnerDetails['specialities'] ?? null,
                $newOwnerDetails['qualifications'] ?? null,
                $newOwnerDetails['scienceDegree'] ?? null
            );

            Log::info('[OwnerNewReplace] Processing employee details.', [
                'employee_id' => $newEmployee->id,
                'legal_entity_id' => $legalEntityId,
            ]);

            $newEmployee->legalEntityUuid = $event->legalEntity?->uuid;

            $newEmployee->save();

            $newEmployee->setSyncStatus(JobStatus::COMPLETED);
            $newEmployee->refresh();

            $legalEntityId = $newEmployee->legal_entity_id;

            setPermissionsTeamId($legalEntityId);

            // If the employee type is OWNER, we need to check if the current owner is different from the one in EHealth.
            if ($newEmployee->employeeType === Role::OWNER->value) {
                // $oldOwner = null when the Legal Entity just created, so we don't need to change anything in this case.
                foreach($oldOwners as $oldOwner) {
                    $currentOwnerUser = User::find($oldOwner->userId);

                    // Just overcautiousness
                    if ($currentOwnerUser) {
                        Repository::legalEntity()->disableOldOwner($oldOwner, $user->id, $event->legalEntity);
                    } else {
                            Log::error('[OwnerNewReplace] User not found for current owner.', [
                            'user_id' => $oldOwner->userId,
                            'legal_entity_uuid' => $event->legalEntity->uuid,
                            'employee_uuid' => $newEmployee->uuid ?? null,
                        ]);

                        throw new RuntimeException( __('auth.login.error.owner_replacement.current_owner_user_not_found'));
                    }
                }
            }

            if (!$user->partyId && $newEmployee->partyId) {
                $user->partyId = $newEmployee->partyId;
                $user->save();

                Log::info('[OwnerNewReplace] Associated User with Party from new Employee record.', ['user_id' => $user->id, 'party_id' => $newEmployee->partyId]);
            }

            // All the going on below is need due to the fact that we need to assign roles based on employee types,
            // and employee types are assigned based on the employee records that are just created.
            $user->refresh();

            if (!$user?->party) {
                Log::error('[OwnerNewReplace] User does not have an associated Party after processing new Employee.', ['user_id' => $user->id, 'legal_entity_uuid' => $event->legalEntity->uuid, 'employee_uuid' => $newEmployee->uuid ?? null]);

                throw new RuntimeException( __('auth.login.error.owner_replacement.new_owner_party_not_found'));
            }

            return true;
        });

        if ($applied) {
            Repository::party()->syncUserEmployeesAndRoles($user->party, $event->legalEntity);
        }
    }

    /**
     * Find the latest pending OWNER email change for this login.
     * If requests share the same created_at timestamp, the highest ID breaks the tie.
     *
     * @param  EHealthUserLogin  $event  Login account and legal entity.
     * @param  string  $uuid  eHealth UUID of the current OWNER employee.
     * @return EmployeeRequest|null The latest matching request, or null if none exists.
     */
    protected function pendingOwnerEdit(EHealthUserLogin $event, string $uuid): ?EmployeeRequest
    {
        return EmployeeRequest::submittedOwnerByEmail($event->legalEntity->id, $event->user->email)
            ->whereHas('employee', fn (EloquentBuilder $query) => $query->whereUuid($uuid)
                ->where('user_id', '!=', $event->user->id))
            ->pendingEhealth()
            ->latest()
            ->latest('id')
            ->first();
    }

    /**
     * Verify that eHealth approved the latest pending OWNER email change for this login.
     * The caller must recheck the request under the employee lock before applying it.
     *
     * @param  EHealthUserLogin  $event  Login account, legal entity and granted scopes.
     * @param  string  $uuid  eHealth UUID of the current OWNER employee.
     * @return array<string, mixed>|null Approved request data with the employee UUID in employee_id,
     *                                   or null if approval cannot be verified.
     */
    protected function ownerEmailDecision(EHealthUserLogin $event, string $uuid): ?array
    {
        if (!\in_array('employee_request:read', $event->scopes, true)) {
            return null;
        }

        $request = $this->pendingOwnerEdit($event, $uuid);

        if (!$request || !$request->revision || $request->revision->status === RevisionStatus::OUTDATED
            || !$event->user->partyId || $request->partyId !== $event->user->partyId
            || ($request->userId !== null && $request->userId !== $event->user->id)
        ) {
            return null;
        }

        try {
            $data = EHealth::employeeRequest()->timeout(self::DISCOVERY_TIMEOUT_SECONDS)->getDetails($request->uuid)->validate();
        } catch (EHealthException|EHealthConnectionException|ValidationException $exception) {
            Log::warning('[OwnerNewReplace] Cannot verify owner edit.', ['request_id' => $request->id, 'error' => $exception::class]);

            return null;
        }

        if ($data['status'] !== Status::APPROVED->value || $data['uuid'] !== $request->uuid
            || $data['email'] !== $event->user->email || $data['employee_type'] !== Role::OWNER->value
            || $data['legal_entity_uuid'] !== $event->legalEntity->uuid || ($data['employee_id'] ?? $uuid) !== $uuid
        ) {
            return null;
        }

        $data['employee_id'] = $uuid;

        return $data;
    }

    /**
     * Check the only approved OWNER and confirm activity from the employee details.
     * Staff logins can continue if the optional lookup fails.
     *
     * @param  EHealthUserLogin  $event
     * @param  bool  $hasOwnerScopes
     * @return array|null
     * @throws RuntimeException|ValidationException
     */
    protected function currentOwnerDetails(EHealthUserLogin $event, bool $hasOwnerScopes): ?array
    {
        $newOwner = null;

        try {
            $employeeApi = EHealth::employee();

            if (!$hasOwnerScopes) {
                $employeeApi->timeout(self::DISCOVERY_TIMEOUT_SECONDS);
            }

            $data = $employeeApi->getMany([
                'legal_entity_id' => $event->legalEntity->uuid,
                'status' => Status::APPROVED->value,
                'employee_type' => Role::OWNER->value,
            ])->validate();

            $newOwner = \count($data) === 1 ? Arr::first($data) : null;

            // Avoid fetching another party's personal details during an ordinary staff login.
            if (!$hasOwnerScopes && (empty($newOwner['uuid'])
                || ($newOwner['party']['uuid'] ?? null) !== $event->user->party->uuid
                || ($newOwner['employee_type'] ?? null) !== Role::OWNER->value
                || ($newOwner['status'] ?? null) !== Status::APPROVED->value)
            ) {
                return null;
            }

            if (empty($newOwner['uuid'])) {
                throw new RuntimeException(__('auth.login.error.owner_replacement.new_owner_employees_not_found'));
            }

            $newOwnerDetails = $employeeApi->getDetails($newOwner['uuid'])->validate();
        } catch (EHealthException|EHealthConnectionException|ValidationException|\TypeError $exception) {
            // A failed optional check must not interrupt login with the existing roles.
            if (!$hasOwnerScopes) {
                return null;
            }

            if ($exception instanceof ValidationException || $exception instanceof \TypeError) {
                throw $exception;
            }

            if (!$newOwner) {
                $exception->handle('Error while getting employees data');

                throw new RuntimeException(__('auth.login.error.owner_replacement.new_owner_employees_not_found'));
            }

            $exception->handle('Error while getting new owner details');

            throw new RuntimeException(__('auth.login.error.owner_replacement.new_owner_details_not_found'));
        }

        // Require the requested OWNER UUID, APPROVED/active state and a party UUID.
        // Check the legal entity UUID when it is returned. Before updateOrCreate(),
        // reject UUID collisions with local employees of another legal entity or employee type.
        if (($newOwnerDetails['uuid'] ?? null) !== $newOwner['uuid']
            || ($newOwnerDetails['employee_type'] ?? null) !== Role::OWNER->value
            || ($newOwnerDetails['status'] ?? null) !== Status::APPROVED->value
            || empty($newOwnerDetails['is_active'])
            || empty($newOwnerDetails['party']['uuid'])
            || ($newOwnerDetails['legal_entity_uuid'] ?? $event->legalEntity->uuid) !== $event->legalEntity->uuid
            || Employee::whereUuid($newOwner['uuid'])->where(
                fn (EloquentBuilder $query): EloquentBuilder => $query
                    ->where('legal_entity_id', '!=', $event->legalEntity->id)
                    ->orWhere('employee_type', '!=', Role::OWNER->value)
            )->exists()
        ) {
            if (!$hasOwnerScopes) {
                return null;
            }

            throw new RuntimeException(__('auth.login.error.owner_replacement.new_owner_details_not_found'));
        }

        return $newOwnerDetails;
    }
}
