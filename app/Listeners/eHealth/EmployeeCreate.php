<?php

declare(strict_types=1);

namespace App\Listeners\eHealth;

use Log;
use Throwable;
use App\Core\Arr;
use Carbon\Carbon;
use App\Models\User;
use App\Enums\Status;
use RuntimeException;
use App\Enums\JobStatus;
use App\Enums\User\Role;
use App\Models\Relations\Party;
use App\Classes\eHealth\EHealth;
use App\Events\EHealthUserLogin;
use App\Repositories\Repository;
use App\Models\Employee\Employee;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Models\Employee\EmployeeRequest;
use App\Services\Employee\EmployeeRequestMatcher;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

class EmployeeCreate
{
    /**
     * @throws Throwable
     */
    public function handle(EHealthUserLogin $event): void
    {
        $role = $this->syncedLoginRole($event);

        if (!$this->syncEmployeesFromEHealth($event, $role) && $role !== null) {
            $this->handleSyncedEmployeeLogin($event, $role);

            $user = $event->user;

            // Confirm the selected position when a previous login has already linked the party.
            if ($user->partyId !== null && !Employee::getEmployeesForParty(
                legalEntityId: $event->legalEntity->id,
                partyId: $user->partyId
            )
                ->whereEmployeeType($role->value)
                ->when($role === Role::PHARMACY_OWNER, fn (EloquentBuilder $query) => $query->whereIsActive(true))
                ->where(fn (EloquentBuilder $query) => $query
                    ->where('user_id', $user->id)
                    ->orWhereHas('users', fn (EloquentBuilder $query) => $query->whereKey($user->id)))
                ->exists()
            ) {
                throw new RuntimeException(__('auth.login.error.no_active_position_for_role', ['role' => $role->value]));
            }
        }
    }

    protected function syncEmployeesFromEHealth(EHealthUserLogin $event, ?Role $selectedRole): bool
    {
        $user = $event->user;

        $employeeRequests = EmployeeRequest::with(['revision', 'employee', 'division'])
            ->where('email', $user->email)
            // Same email can exist across legal entities — never mix foreign LE revisions into this login.
            ->where('legal_entity_id', $event->legalEntity->id)
            ->where(
                fn (EloquentBuilder $q) => $q
                    // Pending eHealth decision: NEW + uuid (current keep-NEW) or legacy SIGNED.
                    // Do not gate on applied_at: LE create stamps applied_at while status stays NEW
                    // (see LegalEntity::createEmployeeRequest) — first OWNER login must still match.
                    ->where(fn (EloquentBuilder $query) => $query->pendingEhealth())
                    // Sync for requests approved through our system and synced before user's first login
                    ->orWhere(
                        fn (EloquentBuilder $query) =>
                        $query->where('status', RequestStatus::APPROVED)
                            ->whereNotNull(['start_date', 'employee_id', 'user_id'])
                            ->where('user_id', $user->id)
                            ->whereHas(
                                'employee',
                                fn (EloquentBuilder $query) => $query->whereNull('user_id')
                            )
                    )
                    // Sync for requests that weren't approved through our system, were imported from EHealth
                    ->orWhere(
                        fn (EloquentBuilder $query) =>
                        $query->where('status', RequestStatus::APPROVED)
                            ->whereNull('user_id')
                            ->whereNotNull(['start_date', 'employee_id'])
                            ->latest('applied_at')
                    )
            )
            ->orderByDesc('created_at')
            ->get();

        if ($employeeRequests->isEmpty()) {
            Log::info('[EmployeeCreate] No pending/approved employee requests for user email.', [
                'user_id' => $user->id,
                'email' => $user->email,
            ]);

            return false;
        }

        Log::info('[EmployeeCreate] Found employee requests to process.', [
            'user_id' => $user->id,
            'request_ids' => $employeeRequests->pluck('id')->all(),
            'statuses' => $employeeRequests->map(fn (EmployeeRequest $r) => $r->status?->value)->all(),
        ]);

        $requestWithParty = $employeeRequests->whereNotNull('party_id')->first();

        // An invited employee must match the selected position before the account is linked to a party.
        if ($selectedRole === null && $requestWithParty) {
            $user->party()->associate($requestWithParty->partyId);
            $user->save();
            $user->refresh();
            Log::info('[EmployeeCreate] Associated new User with existing Party.', ['user_id' => $user->id, 'party_id' => $requestWithParty->partyId]);
        }

        // Exclude pending edits before matching. An approved employee already exists before an edit is confirmed.
        $requestsForMatch = $employeeRequests
            ->when($selectedRole !== null, fn (Collection $requests) => $requests->where('employee_type', $selectedRole->value))
            ->reject(fn (EmployeeRequest $request): bool => $this->shouldSkipPendingEditOnLogin($request))
            ->values();

        $taxIds = $this->collectTaxIds($selectedRole === null ? $employeeRequests : $requestsForMatch);

        if ($taxIds->isEmpty()) {
            Log::warning('[EmployeeCreate] No tax_id found in any pending request revision.', [
                'user_id' => $user->id,
                'request_ids' => $employeeRequests->pluck('id')->all(),
            ]);

            return false;
        }

        [
            'employees' => $employees,
            'stoppedUuids' => $stoppedUuids
        ] = $this->fetchApprovedEmployeesByTaxIds($event->legalEntity->uuid, $taxIds);

        // Save eHealth-confirmed terminations before the local fallback can match stale APPROVED positions.
        // Case when another MIS set the employee as stopped remotely.
        Repository::employee()->markStoppedByUuids($event->legalEntity->id, $stoppedUuids);

        if (empty($employees)) {
            Log::warning('[EmployeeCreate] eHealth returned no APPROVED/REORGANIZED employees for tax_ids.', [
                'user_id' => $user->id,
                'tax_ids' => $taxIds->all(),
                'legal_entity_uuid' => $event->legalEntity->uuid,
            ]);

            return false;
        }

        // This filters out only uuids associated with the current user
        $existingUuids = Employee::whereIn('uuid', array_column($employees, 'uuid'))
            ->whereIn('status', [Status::APPROVED, Status::REORGANIZED])
            ->where('legal_entity_id', $event->legalEntity->id)
            ->whereNotIn('id', $employeeRequests->pluck('employee_id')->filter()->all())
            ->whereHas('users', fn (EloquentBuilder $query) => $query->where('id', $user->id))
            ->pluck('uuid')
            ->all();

        $employees = array_filter($employees, fn (array $employee) => !in_array($employee['uuid'], $existingUuids, true));

        if (empty($employees)) {
            Log::info('[EmployeeCreate] All remote employees already linked to this user.', [
                'user_id' => $user->id,
            ]);

            return false;
        }

        // Pending edits must not apply on login: an APPROVED Employee already exists before email
        // confirmation, so matching remote employees is not proof that EmployeeRequest is APPROVED.
        // Do not call EmployeeRequest APIs here — some roles lack employee_request:read (403).
        // Apply after confirmation via EmployeeRequestActualize / manual sync under a scoped role.

        $matchedEmployee = DB::transaction(function () use (
            $user,
            $employees,
            $employeeRequests,
            $requestsForMatch,
            $event,
            $selectedRole
        ): ?Employee {
            $matches = [];

            foreach ($employees as $eHealthEmployee) {
                if ($selectedRole !== null && $eHealthEmployee['status'] !== Status::APPROVED->value) {
                    continue;
                }

                if (in_array($eHealthEmployee['employee_type'], [Role::OWNER->value, Role::PHARMACY_OWNER->value], true)
                    && !$eHealthEmployee['is_active']) {
                    continue;
                }

                $employeeRequest = $this->findMatchingLocalRequest($requestsForMatch, $eHealthEmployee);

                if (!$employeeRequest) {
                    Log::info('[EmployeeCreate] No local request matched remote employee.', [
                        'user_id' => $user->id,
                        'employee_uuid' => $eHealthEmployee['uuid'] ?? null,
                        'position' => $eHealthEmployee['position'] ?? null,
                        'employee_type' => $eHealthEmployee['employee_type'] ?? null,
                    ]);

                    continue;
                }

                // Do not re-apply an older request while a newer pending edit exists for the same
                // employee (yesterday APPROVED / today still NEW after a fresh signature).
                if ($this->hasNewerPendingEdit($employeeRequest, $employeeRequests)) {
                    Log::info('[EmployeeCreate] Skip stale request apply; newer pending edit exists.', [
                        'user_id' => $user->id,
                        'request_id' => $employeeRequest->id,
                        'employee_id' => $employeeRequest->employeeId,
                    ]);

                    continue;
                }

                $existingEmployee = Employee::whereUuid($eHealthEmployee['uuid'])->lockForUpdate()->first();

                if ($existingEmployee?->status === Status::STOPPED) {
                    continue;
                }

                if ($selectedRole !== null) {
                    $partyUuid = $eHealthEmployee['party']['uuid'] ?? null;

                    if ((
                            $existingEmployee &&
                            (
                                $existingEmployee->legalEntityId !== $event->legalEntity->id ||
                                ($existingEmployee->userId !== null && $existingEmployee->userId !== $user->id)
                            )
                        ) ||
                        ($user->partyId !== null && $user->party?->uuid !== $partyUuid) ||
                        ($employeeRequest->partyId !== null && $employeeRequest->party?->uuid !== $partyUuid)
                    ) {
                        continue;
                    }
                }

                $matches[] = [$employeeRequest, $eHealthEmployee];
            }

            if ($selectedRole !== null && count($matches) !== 1) {
                return null;
            }

            $matchedEmployee = null;

            foreach ($matches as [$employeeRequest, $eHealthEmployee]) {
                // If the employee type is OWNER, we need to check if the current owner is different from the one in EHealth.
                if ($eHealthEmployee['employee_type'] === Role::OWNER->value) {
                    $currOwner = $event->legalEntity->getOwner();

                    // $currOwner = null when the Legal Entity just created, so we don't need to change anything in this case.
                    if ($currOwner?->uuid && $currOwner->uuid !== $eHealthEmployee['uuid']) {
                        $currentOwnerUser = User::find($currOwner->userId);

                        // Just overcautiousness
                        if ($currentOwnerUser) {
                            Repository::legalEntity()->disableOldOwner($currOwner, $user->id, $event->legalEntity);
                        } else {
                            Log::error('[EmployeeCreate] User not found for current owner.', [
                               'user_id' => $currOwner->userId,
                               'legal_entity_uuid' => $event->legalEntity->uuid,
                               'employee_uuid' => $eHealthEmployee['uuid'] ?? null,
                            ]);

                            throw new RuntimeException(__('auth.login.error.owner_replacement.current_owner_user_not_found'));
                        }
                    }
                }

                $dataFromRevision = EHealth::employeeRequest()->mapCreate($employeeRequest->revision->data);
                $dataFromEHealth = Arr::only(
                    $eHealthEmployee,
                    ['uuid', 'status', 'position', 'employee_type', 'start_date', 'end_date', 'is_active']
                );

                $newEmployee = Employee::updateOrCreate(
                    ['uuid' => $dataFromEHealth['uuid']],
                    array_merge($dataFromRevision['employee'], $dataFromEHealth, [
                        'legal_entity_id' => $event->legalEntity->id,
                        'legal_entity_uuid' => $event->legalEntity->uuid,
                        'user_id' => $user->id,
                    ])
                );

                $newEmployee->insertedAt ??= ($employeeRequest->appliedAt ?? Carbon::now());
                $newEmployee->status ??= JobStatus::PARTIAL;
                $newEmployee->divisionUuid ??= ($employeeRequest->divisionUuid ?? null);

                $cleanPartyFromRevision = $dataFromRevision['party'];
                $cleanPartyFromEHealth = Arr::except($eHealthEmployee['party'] ?? [], ['email']);
                $mergedCleanPartyData = array_merge($cleanPartyFromRevision, $cleanPartyFromEHealth);

                $newEmployee = Repository::employee()->updateDetails(
                    $newEmployee,
                    $mergedCleanPartyData,
                    $dataFromRevision['documents'],
                    $dataFromRevision['phones'],
                    $dataFromRevision['educations'] ?? null,
                    $dataFromRevision['specialities'] ?? null,
                    $dataFromRevision['qualifications'] ?? null,
                    $dataFromRevision['science_degree'] ?? null
                );

                Repository::employee()->linkLoginEmployee($user, $newEmployee, $employeeRequest);
                $employeeRequest->revision->update(['status' => RevisionStatus::APPLIED]);

                $matchedEmployee = $newEmployee;
            }

            return $matchedEmployee;
        });

        // A failed remote match triggers the local fallback in handle() for a resolved login role.
        // OWNER and other logins with selectedRole=null continue through the synchronization checks below.
        if (!$matchedEmployee) {
            Log::warning('[EmployeeCreate] Remote employee lookup did not resolve the local request.', [
                'user_id' => $user->id,
                'remote_count' => count($employees),
                'request_ids' => $employeeRequests->pluck('id')->all(),
            ]);

            if ($selectedRole !== null) {
                return false;
            }
        }

        // This means (if NULL) that proceeded the first OWNER's login, so we can skip role sync
        // because roles are assigned based on employee types and employee types are assigned based on employee records that are just created,
        // so if it's first login and OWNER, it means that there is no employee record with employee type OWNER before,
        // so roles will be assigned correctly through EmployeeDetailsUpsert job.
        if (!$event->legalEntity->employeeRequestSyncStatus) {
            return true;
        }

        // All the going on below is need due to the fact that we need to assign roles based on employee types,
        // and employee types are assigned based on the employee records that are just created.
        $user->refresh();

        if ($user?->party) {
            Repository::party()->syncUserEmployeesAndRoles(
                $user->party,
                $event->legalEntity,
                $selectedRole !== null ? $matchedEmployee : null
            );
        }

        return $matchedEmployee !== null;
    }

    /**
     * A synchronized legal entity can resolve a regular employee's selected role from its local records.
     */
    protected function syncedLoginRole(EHealthUserLogin $event): ?Role
    {
        $role = Role::tryFrom((string) session('single_role_login'));

        $legalEntity = $event->legalEntity;

        if (!$role ||
            \in_array($role, [Role::OWNER, Role::REORGANIZATION_OWNER], true) ||
            $legalEntity->employeeSyncStatus !== JobStatus::COMPLETED->value ||
            $legalEntity->employeeRequestSyncStatus !== JobStatus::COMPLETED->value
        ) {
            return null;
        }

        return $role;
    }

    /**
     * Complete a regular employee's login using synchronized local requests and employee records.
     *
     * handle() calls this fallback when the eHealth employee lookup cannot resolve the selected
     * position. syncedLoginRole() enables it after both employee and employee request synchronization
     * have completed for the legal entity. All matching here uses local database records.
     *
     * Approved requests are selected by account email, legal entity, and login role. Their revision
     * identifies the party by tax ID, first and last name, and birth date. The repository then finds
     * an APPROVED employee matching the party, role, position, division, employment start date,
     * and any employee identifiers available in the request. Only owner positions require is_active.
     *
     * For one distinct matching employee, the transaction links the account, party, request, and
     * employee, then calls syncUserEmployeesAndRoles() to synchronize employee links and eligible
     * roles for the party's users. Refreshing the event's user exposes the saved party to the caller.
     *
     * Missing requests or zero or several distinct matches cause an early return before linking.
     * handle() performs the final position check before the controller continues the login flow.
     *
     * @return void
     *
     * @throws Throwable
     */
    protected function handleSyncedEmployeeLogin(EHealthUserLogin $event, Role $role): void
    {
        $legalEntity = $event->legalEntity;

        DB::transaction(function () use ($event, $legalEntity, $role): void {
            $user = User::query()->lockForUpdate()->findOrFail($event->user->id);

            // Load approved EmployeeRequests for this email, legal entity, and role, newest first.
            $requests = EmployeeRequest::approvedForLogin($user->email, $legalEntity->id, $role)
                ->with('revision')
                ->latest('applied_at')
                ->latest('id')
                ->lockForUpdate()
                ->get();

            if ($requests->isEmpty()) {
                return;
            }

            // Match EmployeeRequests to APPROVED employees and deduplicate by employee ID.
            $matches = $requests->map(function (EmployeeRequest $request) use ($user): ?array {
                $employee = Repository::employee()->approvedEmployeeForLoginRequest($request, $user);

                return $employee ? ['request' => $request, 'employee' => $employee] : null;
            })->filter()->unique(fn (array $match): int => $match['employee']->id);

            // Require only one distinct employee before linking the account and assigning roles.
            if ($matches->count() !== 1) {
                Log::info('[EmployeeCreate] No unique synchronized employee for the selected login role.', [
                    'user_id' => $user->id,
                    'legal_entity_id' => $legalEntity->id,
                    'role' => $role->value,
                    'match_count' => $matches->count(),
                ]);

                return;
            }

            ['request' => $request, 'employee' => $employee] = $matches->first();

            $party = $employee->party;

            Repository::employee()->linkLoginEmployee($user, $employee, $request);

            Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity, $employee);

            $event->user->refresh();
        });
    }

    /**
     * @param  Collection<int, EmployeeRequest>  $employeeRequests
     * @return Collection<int, string>
     */
    private function collectTaxIds(Collection $employeeRequests): Collection
    {
        return $employeeRequests
            ->map(fn (EmployeeRequest $request) => data_get($request->revision?->data, 'party.tax_id'))
            ->filter(fn ($taxId) => is_string($taxId) && $taxId !== '')
            ->unique()
            ->values();
    }

    /**
     * Skip applying edit revisions on login while the local request is still pending eHealth.
     * Create requests (no employee_id) may still match an APPROVED Employee after email confirm.
     */
    private function shouldSkipPendingEditOnLogin(EmployeeRequest $employeeRequest): bool
    {
        return $employeeRequest->isPendingEhealth() && filled($employeeRequest->employeeId);
    }

    /**
     * True when another pending edit for the same employee was created later than $request.
     * Prevents login from re-applying yesterday's revision over a newer unsigned/unconfirmed edit.
     *
     * @param  Collection<int, EmployeeRequest>  $employeeRequests
     */
    private function hasNewerPendingEdit(EmployeeRequest $request, Collection $employeeRequests): bool
    {
        if (blank($request->employeeId)) {
            return false;
        }

        return $employeeRequests->contains(
            function (EmployeeRequest $other) use ($request): bool {
                if ($other->id === $request->id) {
                    return false;
                }

                if (!$this->shouldSkipPendingEditOnLogin($other)) {
                    return false;
                }

                if ((int) $other->employeeId !== (int) $request->employeeId) {
                    return false;
                }

                return $other->created_at > $request->created_at
                    || ((string) $other->created_at === (string) $request->created_at && $other->id > $request->id);
            }
        );
    }

    /**
     * @param  Collection<int, string>  $taxIds
     * @return array{employees: list<array<string, mixed>>, stoppedUuids: list<string>}
     */
    private function fetchApprovedEmployeesByTaxIds(string $legalEntityUuid, Collection $taxIds): array
    {
        $employees = [];
        $stopped = [];

        foreach ($taxIds as $taxId) {
            try {
                $employeeList = EHealth::employee()->getMany(
                    [
                        'legal_entity_id' => $legalEntityUuid,
                        'tax_id' => $taxId,
                        'page_size' => config('ehealth.api.page_size_max')
                    ],
                    withIdentity: true
                )->validate();
            } catch (Throwable $e) {
                Log::error('[EmployeeCreate] Failed to fetch employees from eHealth.', [
                    'tax_id' => $taxId,
                    'legal_entity_uuid' => $legalEntityUuid,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            foreach ($employeeList as $employee) {
                $uuid = $employee['uuid'] ?? null;

                if ($uuid === null) {
                    continue;
                }

                if ($employee['status'] === Status::STOPPED->value) {
                    $stopped[$uuid] = true;
                } elseif (\in_array($employee['status'], [Status::APPROVED->value, Status::REORGANIZED->value], true)) {
                    $employees[$uuid] = $employee;
                }
            }
        }

        // Return confirmed terminations so the caller can update the local status before the fallback.
        return ['employees' => array_values(array_diff_key($employees, $stopped)), 'stoppedUuids' => array_keys($stopped)];
    }

    /**
     * This matching logic is fragile as it relies on text fields.
     * A more robust solution would be to use a unique token exchanged during the signing process.
     * This implementation is kept for now but should be considered for a future upgrade.
     *
     * @param  Collection<int, EmployeeRequest>  $employeeRequests
     * @param  array<string, mixed>  $employee
     */
    private function findMatchingLocalRequest(Collection $employeeRequests, array $employee): ?EmployeeRequest
    {
        $remoteTaxId = $employee['party']['tax_id'] ?? null;

        $candidates = $employeeRequests
            ->when(
                is_string($remoteTaxId) && $remoteTaxId !== '',
                fn (Collection $requests) => $requests->filter(
                    fn (EmployeeRequest $request) => data_get($request->revision?->data, 'party.tax_id') === $remoteTaxId
                )
            )
            ->where('position', $employee['position'])
            ->where('employee_type', $employee['employee_type'])
            ->filter(function (EmployeeRequest $request) use ($employee): bool {
                $employeeUuid = data_get($request->revision?->data, 'employee_uuid');
                if (filled($employeeUuid) && $employeeUuid !== ($employee['uuid'] ?? null)) {
                    return false;
                }

                if (!$request->employeeId && blank($employeeUuid)
                    && ($request->division?->uuid ?? $request->divisionUuid) !== EmployeeRequestMatcher::remoteDivisionUuid($employee)) {
                    return false;
                }

                return !$request->employeeId
                    || Repository::employee()->employeeForRequest($request)?->uuid === ($employee['uuid'] ?? null);
            });

        $matches = $candidates
            ->filter(function (EmployeeRequest $employeeRequest) use ($employee) {
                $party = $employeeRequest->revision->data['party'];
                $namesMatch = $party['first_name'] === $employee['party']['first_name']
                    && $party['last_name'] === $employee['party']['last_name']
                    && $party['second_name'] === $employee['party']['second_name'];

                $eHealthDateString = $employee['start_date'] ?? null;

                if (\is_null($eHealthDateString)) {
                    return false;
                }

                // If start date is not provided in the request or names do not match, one cannot be sure that it's the same employee,
                // so we will try to find any employee with the same position and employee type and with the same party data,
                // and if there is only one such employee, we will assume that it's the same employee and use its start date
                // for comparison, otherwise we will return false because of ambiguity.
                if (\is_null($employeeRequest->startDate) || !$namesMatch) {
                    $partyUuid = $employee['party']['uuid'] ?? null;
                    $party = Party::where('uuid', $partyUuid)->first();

                    if (!$party) {
                        return false;
                    }

                    $matchedEmployee = Employee::matchingEmployee(
                        legalEntityUuid: $employeeRequest->legalEntityUuid,
                        employeeType: $employeeRequest->employeeType,
                        position: $employeeRequest->position,
                        partyId: $party->id,
                    )->where('status', Status::APPROVED)->first();

                    if (!$matchedEmployee) {
                        return false;
                    }

                    // Owner/party edits often leave employee_requests.start_date NULL and may omit
                    // employee_request_data.start_date in revision JSON — never use bare ['start_date'].
                    $fallbackStartDate = data_get($employeeRequest->revision?->data, 'employee_request_data.start_date')
                        ?? data_get($employeeRequest->revision?->data, 'employee.start_date');

                    if (!is_string($fallbackStartDate) || $fallbackStartDate === '') {
                        $localStart = $matchedEmployee->startDate;
                        $fallbackStartDate = $localStart instanceof \DateTimeInterface
                            ? $localStart->format('Y-m-d')
                            : (is_string($localStart) && $localStart !== '' ? $localStart : null);
                    }

                    if (!$fallbackStartDate) {
                        return false;
                    }

                    $employeeRequest->startDate = $fallbackStartDate;
                    $namesMatch = true; // If we have found the employee by other parameters and got the start date,
                    // we can assume that names match because of the uniqueness of the employee record

                }

                $datesMatch = EmployeeRequestMatcher::datesMatchSameDay(
                    $employeeRequest->startDate,
                    $eHealthDateString
                );

                return $namesMatch && $datesMatch;
            })
            ->sortByDesc(fn (EmployeeRequest $request) => [$request->created_at?->timestamp ?? 0, $request->id]);

        $linked = $matches->first(fn (EmployeeRequest $request): bool => filled($request->employeeId)
            || filled(data_get($request->revision?->data, 'employee_uuid')));

        return $linked ?? ($matches->count() === 1 ? $matches->first() : null);
    }
}
