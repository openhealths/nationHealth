<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Arr;
use App\Dto\Employee\Model as EmployeeData;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Exceptions\MedicalEvents\ApprovalVerificationException;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\Relations\Party;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Log;
use Throwable;
use UnexpectedValueException;

readonly class EmployeeRepository
{
    public function hasPartyInLegalEntity(int $partyId, int $legalEntityId): bool
    {
        return Employee::wherePartyId($partyId)->whereLegalEntityId($legalEntityId)->exists();
    }

    /**
     * Check whether the user's latest submitted (sended to eHealth) OWNER request in the legal entity
     * is current and either pending in eHealth or approved but not yet synchronized.
     *
     * @param  User  $user
     * @param  int  $legalEntityId
     * @return bool
     */
    public function isPendingOwnerRequest(User $user, int $legalEntityId): bool
    {
        // Check if the user has a pending OWNER request in the given legal entity.
        $request = EmployeeRequest::submittedOwnerByEmail($legalEntityId, $user->email)
            ->with('revision')
            ->latest('id')
            ->first();

        if (!$request || $request->revision?->status === RevisionStatus::OUTDATED) {
            return false;
        }

        return $request->isPendingEhealth()
            || ($request->status === RequestStatus::APPROVED && $request->syncStatus !== JobStatus::COMPLETED->value);
    }

    public function requestMatchesEmployee(EmployeeRequest $request, Employee $employee): bool
    {
        if ((int) $request->legalEntityId !== (int) $employee->legalEntityId
            || ($request->employeeId !== null && (int) $request->employeeId !== (int) $employee->id)
            || ($request->partyId !== null && (int) $request->partyId !== (int) $employee->partyId)) {
            return false;
        }

        $employeeUuid = data_get($request->revision?->data, 'employee_uuid');
        if (filled($employeeUuid) && $employeeUuid !== $employee->uuid) {
            return false;
        }

        // Position and type are editable values, not identity, once the Employee is known.
        if ($request->employeeId !== null || filled($employeeUuid)) {
            return true;
        }

        $revisionEmployeeType = data_get($request->revision?->data, 'employee_request_data.employee_type');
        $revisionPosition = data_get($request->revision?->data, 'employee_request_data.position');
        if ((filled($request->employeeType) && $request->employeeType !== $employee->employeeType)
            || (filled($request->position) && $request->position !== $employee->position)
            || (filled($revisionEmployeeType) && $revisionEmployeeType !== $employee->employeeType)
            || (filled($revisionPosition) && $revisionPosition !== $employee->position)) {
            return false;
        }

        if ($request->partyId !== null) {
            return true;
        }

        $party = $employee->party;
        $partyUuid = data_get($request->revision?->data, 'party.uuid');
        $taxId = data_get($request->revision?->data, 'party.tax_id');

        return $party && ((filled($partyUuid) && $partyUuid === $party->uuid)
            || (filled($taxId) && $taxId === $party->taxId));
    }

    public function employeeForRequest(EmployeeRequest $request): ?Employee
    {
        $employee = $request->employee;

        return $employee && $this->requestMatchesEmployee($request, $employee) ? $employee : null;
    }

    public function latestDraftForEmployee(Employee $employee): ?EmployeeRequest
    {
        return EmployeeRequest::whereEmployeeId($employee->id)
            ->whereLegalEntityId($employee->legalEntityId)
            ->whereNull('uuid')
            ->whereNull('applied_at')
            ->with('revision')
            ->latest()
            ->latest('id')
            ->get()
            ->first(fn(EmployeeRequest $request): bool => $this->requestMatchesEmployee($request, $employee));
    }

    public function requestForEmployeeDetails(Employee $employee, ?string $divisionUuid, ?string $startDate): ?EmployeeRequest
    {
        $requests = EmployeeRequest::whereLegalEntityId($employee->legalEntityId)
            ->whereNotNull('uuid')
            ->whereDoesntHave('revision', fn (Builder $query) => $query->whereStatus(RevisionStatus::OUTDATED))
            ->where(fn(Builder $query) => $query->whereEmployeeId($employee->id)
                ->orWhere(fn(Builder $unlinked) => $unlinked->whereNull('employee_id')
                    ->whereEmployeeType($employee->employeeType)
                    ->wherePosition($employee->position)
                    ->where('division_uuid', $divisionUuid)
                    ->where('start_date', $startDate)))
            ->where(fn(Builder $query) => $query->wherePartyId($employee->partyId)->orWhereNull('party_id'))
            ->with('revision')
            ->latest('applied_at')
            ->latest('id')
            ->get()
            ->filter(fn(EmployeeRequest $request): bool => $this->requestMatchesEmployee($request, $employee));

        $linked = $requests->first(fn(EmployeeRequest $request): bool => (int) $request->employeeId === (int) $employee->id);

        // Find the latest linked approval even when the employee's editable fields are outdated.
        $approved = $requests->first(fn(EmployeeRequest $request): bool => (int) $request->employeeId === (int) $employee->id
            && $request->status === RequestStatus::APPROVED
            && $request->appliedAt !== null);

        return $approved ?? $linked ?? ($requests->count() === 1 ? $requests->first() : null);
    }

    /**
     * Link the matching request and use only a completed approval to update the position's account.
     * A completed approval replaces the account link only once the new user exists locally.
     * The creation date comes from the approved creation request.
     *
     * @param  Employee  $employee
     * @return void
     * @throws Throwable
     */
    public function linkEmployeeRequest(Employee $employee): void
    {
        try {
            DB::transaction(function () use ($employee): void {
                $employee->refreshForUpdate();

                $request = $this->requestForEmployeeDetails($employee, $employee->divisionUuid, $employee->getRawOriginal('start_date'));

                $hasApprovedRequest = $request?->status === RequestStatus::APPROVED
                    && $request->syncStatus === JobStatus::COMPLETED->value
                    && $request->appliedAt !== null;

                // An unresolved approval can keep an existing account link but cannot establish a new one.
                if ($request?->status === RequestStatus::APPROVED && !$hasApprovedRequest && $request->employeeId === null) {
                    return;
                }

                $request?->update([
                    'employee_id' => $employee->id,
                    'party_id' => $request->partyId ?? $employee->partyId,
                ]);

                $userId = $employee->userId;

                if ($hasApprovedRequest) {
                    if ($request->email) {
                        $userId = User::whereEmail($request->email)->toBase()->value('id') ?? $userId;
                    }

                    $creationRequest = $this->approvedCreationRequest($employee);

                    // Recover an older creation date without moving an existing position date forward.
                    if ($creationRequest && ($employee->insertedAt === null || $creationRequest->appliedAt->lt($employee->insertedAt))) {
                        $employee->insertedAt = $creationRequest->getRawOriginal('applied_at');
                    }
                }

                $this->updateEmployeeAccount($employee, $userId);
            });
        } catch (Throwable $exception) {
            Log::error('[EmployeeRepository] Failed to link employee request to position', [
                'employee_id' => $employee->id,
                'legal_entity_id' => $employee->legalEntityId,
                'exception_type' => $exception::class,
                'error_code' => $exception->getCode(),
                'error' => $exception instanceof QueryException ? null : $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    /**
     * Update the employee's account with the new user ID and revoke access from the previous owner if necessary.
     *
     * @param  Employee  $employee
     * @param  int|null  $userId
     * @return void
     */
    private function updateEmployeeAccount(Employee $employee, ?int $userId): void
    {
        $previousUserId = $employee->userId;
        $employee->update(['user_id' => $userId]);

        // Replacing the only direct link can exclude the previous account from User::allRelated().
        if ($previousUserId !== null && $previousUserId !== $userId) {
            $this->revokePreviousOwnerAccessIfNeeded($employee, $previousUserId);
        }
    }

    /**
     * Find the request that relies on the employee's original creation date.
     *
     * @param  Employee  $employee
     * @return EmployeeRequest|null The earliest synchronized creation approval, or null if none is available.
     */
    protected function approvedCreationRequest(Employee $employee): ?EmployeeRequest
    {
        return EmployeeRequest::forCreationDate($employee)
            ->with('revision')
            ->oldest('applied_at')
            ->oldest('id')
            ->get()
            ->first(fn(EmployeeRequest $request): bool => $request->isCreationRequest());
    }

    /**
     * Revoke the former account's owner access unless it has an active OWNER position or a pending invitation in this legal entity.
     * Called inside the account-link transaction so a failed revocation also rolls back the transfer.
     * Explicitly load the position's legal entity when the caller has not loaded that relation.
     *
     * @param  Employee  $employee
     * @param  int  $previousUserId
     * @return void
     */
    protected function revokePreviousOwnerAccessIfNeeded(Employee $employee, int $previousUserId): void
    {
        $legalEntityId = $employee->legalEntityId;
        $previousUser = User::whereKey($previousUserId)->lockForUpdate()->first();

        if (!$previousUser) {
            return;
        }

        if (Employee::activeOwnerForUser($previousUserId, $employee->loadMissing('legalEntity')->legalEntity)
            ->exists()) {
            return;
        }

        if ($legalEntityId !== null && $this->isPendingOwnerRequest($previousUser, $legalEntityId)) {
            return;
        }

        $savedTeamId = getPermissionsTeamId();

        try {
            setPermissionsTeamId($legalEntityId);
            $previousUser->revokeOwnerAccess();
        } finally {
            setPermissionsTeamId($savedTeamId);
        }
    }

    /**
     * Update employee account links after details are available, then synchronize roles once per party.
     * Include employees from stored completed approvals to recover work lost with an interrupted request chain.
     *
     * @param  array<int, int>  $employeeIds
     * @param  LegalEntity  $legalEntity
     * @return void
     * @throws Throwable
     */
    public function syncEmployeeAccounts(array $employeeIds, LegalEntity $legalEntity): void
    {
        $employees = Employee::whereLegalEntityId($legalEntity->id)
            ->where(fn(Builder $query) => $query->whereKey($employeeIds)
                ->orWhereIn('id', EmployeeRequest::whereLegalEntityId($legalEntity->id)
                    ->whereNotNull('uuid')
                    ->whereStatus(RequestStatus::APPROVED)
                    ->where('sync_status', JobStatus::COMPLETED->value)
                    ->whereNotNull('applied_at')
                    ->whereNotNull('employee_id')
                    ->select('employee_id')))
            ->whereNotNull('party_id')
            ->orderBy('id')
            ->with('party')
            ->get();

        $firstFailure = null;

        foreach ($employees->groupBy('party_id') as $partyId => $positions) {
            try {
                DB::transaction(function () use ($positions, $legalEntity): void {
                    foreach ($positions as $employee) {
                        $this->linkEmployeeRequest($employee);
                    }

                    Repository::party()->syncUserEmployeesAndRoles($positions->first()->party, $legalEntity);
                });
            } catch (Throwable $exception) {
                $firstFailure ??= $exception;
                Log::error('[EmployeeRepository] Party account sync failed', [
                    'legal_entity_id' => $legalEntity->id,
                    'party_id' => $partyId,
                    'exception_type' => $exception::class,
                    'error_code' => $exception->getCode(),
                ]);
            }
        }

        // Let the caller retry failed work without rolling back successful parties.
        if ($firstFailure !== null) {
            throw $firstFailure;
        }
    }

    /**
     * Recover an account and its party from the latest synchronized approval for the position.
     * Approved edits without a start date do not need to be applied again during login.
     *
     * @throws Throwable
     */
    public function linkAccountFromApprovedEdit(User $user, LegalEntity $legalEntity): void
    {
        try {
            DB::transaction(function () use ($user, $legalEntity): void {
                $approvedRequests = EmployeeRequest::whereLegalEntityId($legalEntity->id)
                    ->whereStatus(RequestStatus::APPROVED)
                    ->whereDoesntHave('revision', fn (Builder $query) => $query->whereStatus(RevisionStatus::OUTDATED))
                    ->whereNotNull(['uuid', 'applied_at']);

                $employees = Employee::forApprovedEditLogin($user, $legalEntity, $approvedRequests)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($employees->isEmpty()) {
                    return;
                }

                $currentUser = $user->newModelQuery()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                // Check the latest approval across all email addresses, including approvals still awaiting synchronization.
                $latestRequests = $approvedRequests->whereIn('employee_id', $employees->modelKeys())
                    ->with('revision')
                    ->latest('applied_at')
                    ->latest('id')
                    ->get()
                    ->unique('employee_id')
                    ->keyBy('employee_id');

                $employees = $employees->filter(function (Employee $employee) use ($currentUser, $latestRequests): bool {
                    $request = $latestRequests->get($employee->id);

                    return $request
                        && $request->email === $currentUser->email
                        && $request->startDate === null
                        && $request->syncStatus === JobStatus::COMPLETED->value
                        && ($request->userId === null || $request->userId === $currentUser->id)
                        && ($currentUser->partyId === null || $currentUser->partyId === $employee->partyId)
                        && ($employee->userId === $currentUser->id || $request->partyId === $employee->partyId)
                        && $this->requestMatchesEmployee($request, $employee);
                });

                $partyIds = $employees->pluck('party_id')->unique();

                if ($partyIds->count() !== 1) {
                    return;
                }

                if ($currentUser->partyId === null) {
                    $currentUser->party()->associate($partyIds->first());
                    $currentUser->save();
                }

                foreach ($employees as $employee) {
                    if ($employee->userId !== $currentUser->id) {
                        $this->updateEmployeeAccount($employee, $currentUser->id);
                    }
                }

                $user->refresh();

                Repository::party()->syncUserEmployeesAndRoles($user->party, $legalEntity);

                Log::info('[EmployeeRepository] Recovered employee account from approved edit.', [
                    'user_id' => $user->id, 'party_id' => $user->partyId, 'employee_ids' => $employees->modelKeys(),
                ]);
            });
        } catch (Throwable $exception) {
            Log::error('[EmployeeRepository] Failed to recover employee account from approved edit', [
                'user_id' => $user->id,
                'legal_entity_id' => $legalEntity->id,
                'exception_type' => $exception::class,
                'error_code' => $exception->getCode(),
                'error' => $exception instanceof QueryException ? null : $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    /** @return list<array<string, mixed>> */
    public function originalSpecialities(Employee|EmployeeRequest|null $source, ?int $legalEntityId, string $employeeType): array
    {
        $employee = $source instanceof EmployeeRequest ? $this->employeeForRequest($source) : $source;

        if (!$employee
            || !$employee->exists
            || (int) $employee->legalEntityId !== $legalEntityId
            || $employee->employeeType !== $employeeType
            || $employee->status !== Status::APPROVED) {
            return [];
        }

        $employee->loadMissing('specialities');

        return Arr::toCamelCase($employee->specialities->toArray());
    }

    public function activeForLegalEntity(User $user, LegalEntity $legalEntity, array $employeeTypes, ?string $employeeUuid = null): ?Employee
    {
        return Employee::forUserInLegalEntity($user, $legalEntity)->whereIn('employee_type', $employeeTypes)
            ->when($employeeUuid !== null, fn(Builder $query) => $query->whereUuid($employeeUuid))
            ->orderBy('id')->first();
    }

    /**
     * Select an active employee linked to the user in the given legal entity for approval creation.
     *
     * Requires an eHealth UUID and an available login role granting `approval:create`,
     * as checked by the `createForEmployee` policy. Prefers DOCTOR, then SPECIALIST,
     * then other eligible types; employees of the same priority are ordered by ID.
     *
     * @param  User  $user  The user whose linked employees are searched.
     * @param  LegalEntity  $legalEntity  The legal entity in which the approval is created.
     * @return Employee The first eligible employee.
     * @throws ApprovalVerificationException If no eligible employee is found.
     */
    public function forApproval(User $user, LegalEntity $legalEntity): Employee
    {
        $employee = $user->employees()
            ->whereLegalEntityId($legalEntity->id)
            ->active()
            ->whereNotNull('uuid')
            ->orderByRaw("CASE employee_type WHEN 'DOCTOR' THEN 0 WHEN 'SPECIALIST' THEN 1 ELSE 2 END")
            ->orderBy('employees.id')
            ->get()
            ->first(static fn(Employee $employee): bool => $user->can('createForEmployee', [Approval::class, $employee]));

        if ($employee === null) {
            throw new ApprovalVerificationException(ApprovalVerificationException::EMPLOYEE_UNAVAILABLE);
        }

        return $employee;
    }

    /**
     * Creates a new EmployeeRequest draft from prepared data.
     * This is a universal method that only handles database persistence.
     *
     * @param  array  $employeeRequestData  The prepared data for the request itself.
     * @param  LegalEntity  $legalEntity  The associated LegalEntity model.
     * @param  Employee|null  $employee  (Optional) The existing employee being edited.
     * @return EmployeeRequest
     */
    public function createEmployeeRequestDraft(array $employeeRequestData, LegalEntity $legalEntity, ?Employee $employee = null): EmployeeRequest
    {
        $employeeRequest = new EmployeeRequest();
        $employeeRequest->fill($employeeRequestData);
        $employeeRequest->status = RequestStatus::NEW;
        $employeeRequest->legalEntity()->associate($legalEntity);

        if ($employee) {
            $employeeRequest->employee()->associate($employee);
        }

        $employeeRequest->save();

        return $employeeRequest;
    }

    /**
     * Upserts one validated page of Get Employees list for the legal entity by uuid.
     *
     * Party, professional and legal entity data are not written. Status ENTERED IN ERROR is stored as ENTERED_IN_ERROR.
     * The division is resolved from division.uuid or division_id; an absent or unknown one keeps the stored value.
     * Rows with different key sets are upserted separately.
     *
     * @param  list<array<string, mixed>>  $employees  Items validated by Employee::getMany(..., withIdentity: true).
     * @param  LegalEntity  $legalEntity
     */
    public function upsertFromList(array $employees, LegalEntity $legalEntity): void
    {
        $divisionUuidOf = static fn(array $employee): mixed => Arr::get($employee, 'division.uuid')
            ?? ($employee['division_id'] ?? null);

        $divisionIds = Division::whereIn('uuid', collect($employees)->map($divisionUuidOf)->filter()->unique())
            ->pluck('id', 'uuid');

        $rows = array_map(static function (array $employee) use ($divisionIds, $divisionUuidOf, $legalEntity): array {
            $divisionUuid = $divisionUuidOf($employee);
            $row = Arr::except($employee, ['party', 'doctor', 'division', 'division_id']);
            $row['status'] = str_replace(' ', '_', $row['status']);
            $row['legal_entity_id'] = $legalEntity->id;
            $row['sync_status'] = JobStatus::PARTIAL->value;

            if (is_string($divisionUuid) && isset($divisionIds[$divisionUuid])) {
                $row['division_id'] = $divisionIds[$divisionUuid];
                $row['division_uuid'] = $divisionUuid;
            }

            ksort($row);

            return $row;
        }, $employees);

        collect($rows)
            ->groupBy(static fn(array $row): string => implode(',', array_keys($row)))
            ->each(static fn(Collection $group) => Employee::upsert($group->all(), uniqueBy: ['uuid']));
    }

    /**
     * Updates status, position, dates and is_active of the position from Get Employee details.
     *
     * The ENTERED IN ERROR status is stored as ENTERED_IN_ERROR.
     * The row must match the details uuid and keep its loaded status and end_date.
     *
     * @param  Employee  $employee  Position to update.
     * @param  EmployeeData  $data  Position data mapped from EmployeeDetails.
     * @return Employee
     * @throws UnexpectedValueException When the status is not an employee status.
     * @throws Throwable When the row does not match or the transaction fails.
     */
    public function updateEmployeeData(Employee $employee, EmployeeData $data): Employee
    {
        return DB::transaction(static function () use ($employee, $data): Employee {
            $status = Status::tryFrom(str_replace(' ', '_', $data->status));
            if (!$status?->isEmploymentStatus()) {
                throw new UnexpectedValueException('Невідомий статус посади у відповіді ЕСОЗ.');
            }

            Employee::unchangedSinceLoaded($employee, $data->uuid)->lockForUpdate()->firstOrFail();

            objectMapper()->map($data, $employee);
            $employee->status = $status;
            $employee->save();

            return $employee;
        });
    }

    /**
     * @param  Employee|EmployeeRequest  $employee  the model or identifier (ID or UUID) of the employee to update
     * @param  array  $party
     * @param  array|null  $documents  null keeps the stored documents; [] removes them.
     * @param  array|null  $phones  null keeps the stored phones; [] removes them.
     * @param  array|null  $educations
     * @param  array|null  $specialities
     * @param  array|null  $qualifications
     * @param  array|null  $scienceDegree  null keeps the stored degree; [] removes it.
     * @return Employee|EmployeeRequest Updated employee
     * @throws Throwable
     */
    public function updateDetails(
        Employee|EmployeeRequest $employee,
        array $party,
        ?array $documents,
        ?array $phones,
        ?array $educations = null,
        ?array $specialities = null,
        ?array $qualifications = null,
        ?array $scienceDegree = null,
    ): Employee|EmployeeRequest {
        $model = $employee;

        DB::transaction(function () use ($model, $party, $documents, $phones, $educations, $specialities, $qualifications, $scienceDegree) {
            $partyAttributes = array_diff_key($party, array_flip(['documents', 'phones']));

            $this->updatePartyByUuid($model, $partyAttributes);

            $model->party->syncMany('documents', $documents);
            $model->party->syncMany('phones', $phones);
            $model->syncMany('educations', $educations);
            $model->syncMany('specialities', $specialities);
            $model->syncMany('qualifications', $qualifications);

            if ($scienceDegree === []) {
                $model->scienceDegree()->delete();
            } elseif ($scienceDegree !== null) {
                $model->scienceDegree()->updateOrCreate([], $scienceDegree);
            }
        });

        return $model;
    }

    /**
     * Returns a Query Builder for Parties, sorted by the latest activity date.
     *
     * Mechanism:
     * Builds a query for parties linked to employees of a legal entity, ordered by latest employee activity.
     *
     * @param  int  $legalEntityId
     * @return Builder|QueryBuilder
     */
    public function getPartiesWithLatestActivityQuery(int $legalEntityId): Builder|QueryBuilder
    {
        $employeesQuery = Employee::selectRaw('party_id, MAX(updated_at) as last_employee_at')
            ->where('legal_entity_id', $legalEntityId)
            ->groupBy('party_id');

        return Party::query()
            ->select('parties.*')
            ->addSelect([
                'emp_stat.last_employee_at',
            ])
            ->leftJoinSub($employeesQuery, 'emp_stat', 'parties.id', '=', 'emp_stat.party_id')
            ->with([
                'phones',
                'employees' => fn($q) => $q
                    ->where('legal_entity_id', $legalEntityId)
                    ->orderByDesc('updated_at')
                    ->with(['division']),
            ])
            ->orderByRaw("COALESCE(emp_stat.last_employee_at, '1970-01-01') DESC");
    }

    /**
     * The logic behind the party update or create is as follows:
     * 1. Check party by UUID. Possible scenario: the party already exists in the system
     * 2. If user already has a party, update it.
     * 3. If user does not have a party, but there is a party with the same UUID, update it and establish the relation.
     * 4. If neither of the above, create a new party and establish the relation.
     * 5. If the model is linked to a different Party than the one that already owns this UUID,
     *    relink to that Party and update it. Never copy the UUID onto the currently linked row.
     */
    protected function updatePartyByUuid(Employee|EmployeeRequest $model, array $party): void
    {
        unset($party['email']);
        $partyUuid = Arr::get($party, 'uuid');
        // A missing uuid must not become WHERE uuid IS NULL: that row is a different person
        // created moments earlier, and the next hire would overwrite their name.
        $partyByUuid = is_string($partyUuid) && $partyUuid !== ''
            ? Party::whereUuid($partyUuid)->first()
            : null;

        // If the model doesn't have a party and party doesn't exist, create new one. It's a brand-new person
        if (!$partyByUuid && !$model->party) {
            $newParty = new Party($party);
            $newParty->save();
            $model->party()->associate($newParty)->save();

            // If the model doesn't have a related party but the party already exists, update it and relate - the scenario of a new employee with already created person/party
        } elseif ($partyByUuid && !$model->party) {
            $partyByUuid->update($party);
            $model->party()->associate($partyByUuid)->save();

            // The model already has a related party, update it and change the UUID - the case when eHealth creates another party, probably merge scenario
        } elseif (!$partyByUuid && $model->party) {
            $model->party()->update($party);

            // Both the model and the party exist, check if they are the same
        } elseif ($partyByUuid && $model->party) {

            // If both the ID and UUID are the same, just update
            if ($partyByUuid->id === $model->party->id && $partyByUuid->uuid === $model->party->uuid) {
                $model->party()->update($party);
            } else {
                // party()->update() is a mass update constrained to the current party_id
                // at the moment party() is called. Writing this payload there copies the
                // eHealth UUID onto the draft row and hits parties_uuid_unique.
                // Relink first, then update the row that already owns the UUID.
                $previousPartyUuid = $model->party->uuid;
                $previousPartyId = $model->partyId;

                $model->party()->associate($partyByUuid)->save();
                $partyByUuid->update($party);

                if ($model instanceof Employee) {
                    EmployeeRequest::whereEmployeeId($model->id)
                        ->whereLegalEntityId($model->legalEntityId)
                        ->wherePartyId($previousPartyId)
                        ->update(['party_id' => $partyByUuid->id]);
                }

                Log::warning('Potential party merge scenario detected', [
                    'model_party_uuid' => $previousPartyUuid,
                    'ehealth_party_uuid' => $partyByUuid->uuid,
                    'updated_with_ehealth_data' => true,
                    'relinked_to_existing_party' => true,
                ]);
            }
        }
    }
}
