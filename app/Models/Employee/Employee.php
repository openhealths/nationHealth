<?php

declare(strict_types=1);

namespace App\Models\Employee;

use App\Casts\EHealthDateCast;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Models\Declaration;
use App\Models\LegalEntity;
use App\Models\Relations\Education;
use App\Models\Relations\Qualification;
use App\Models\Relations\ScienceDegree;
use App\Models\Relations\Speciality;
use App\Models\ReorganizationEmployeeDeclaration;
use App\Models\User;
use Carbon\Carbon;
use Database\Factories\Employee\EmployeeFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class Employee extends BaseEmployee
{
    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    protected $table = 'employees';

    /**
     * Recheck roles when the position's status, active flag or linked party changes, even without a new request.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::updated(static function (Employee $employee): void {
            if ($employee->wasChanged(['status', 'is_active', 'party_id'])) {
                EmployeeRequest::whereLegalEntityId($employee->legalEntityId)
                    ->whereEmployeeId($employee->id)
                    ->whereNotNull('account_sync_status')
                    ->toBase()
                    ->update(['account_sync_status' => null]);
            }
        });
    }

    /**
     * Merging parent casts with specific ones for this model.
     */
    protected $casts = [
        'status' => Status::class,
        'start_date' => EHealthDateCast::class,
        'end_date' => EHealthDateCast::class,
    ];

    public function positionLabel(): string
    {
        $position = (string) $this->position;

        return $this->employeeDictionaryLabel('POSITION', $position)
            ?? (preg_match('/^[A-Z][A-Z0-9_]*$/', $position) || $position === ''
                ? (Role::tryFrom($this->employeeType)?->label() ?? __('approval.employee'))
                : $position);
    }

    public function specialityLabels(): array
    {
        return $this->specialities->where('specialityOfficio', true)->map(
            fn($speciality): ?string
            => $this->employeeDictionaryLabel('SPECIALITY_TYPE', $speciality->speciality),
        )->filter()->unique()->values()->all();
    }

    private function employeeDictionaryLabel(string $name, string $code): ?string
    {
        if ($code === '') {
            return null;
        }
        try {
            $basics = app(\App\Services\Dictionary\DictionaryManager::class)->basics();
            $dictionary = $basics->firstWhere('name', $name) ?? $basics->firstWhere('name', 'eHealth/' . $name);

            // Historical employees may still use a deactivated dictionary value.
            return collect($dictionary['values'] ?? [])->firstWhere('code', $code)['description'] ?? null;
        } catch (\Exception) {
            return null;
        }
    }

    // --- EMPLOYEE-SPECIFIC RELATIONS ---

    /**
     * The account assigned directly to this position.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The users that belong to the employee
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'employee_users', 'employee_id', 'user_id');
    }

    public function declarations(): HasMany
    {
        return $this->hasMany(Declaration::class);
    }

    public function educations(): MorphMany
    {
        return $this->morphMany(Education::class, 'educationable');
    }

    public function scienceDegree(): MorphOne
    {
        return $this->morphOne(ScienceDegree::class, 'science_degreeable');
    }

    public function qualifications(): MorphMany
    {
        return $this->morphMany(Qualification::class, 'qualificationable');
    }

    public function specialities(): MorphMany
    {
        return $this->morphMany(Speciality::class, 'specialityable');
    }

    public function reorganizedEmployeeDeclarations(): HasMany
    {
        return $this->hasMany(ReorganizationEmployeeDeclaration::class, 'employee_id');
    }

    /**
     * Get the declarations associated with this employee through the reorganization process.
     *
     * @return BelongsToMany<Declaration, ReorganizationEmployeeDeclaration>
     */
    public function reorganizedDeclarations(): BelongsToMany
    {
        return $this->belongsToMany(
            Declaration::class,
            'reorganization_employee_declarations',
        )
            ->using(ReorganizationEmployeeDeclaration::class)
            ->withPivot([
                'legal_entity_uuid',
                'employee_uuid',
                'declaration_uuid',
                'person_uuid',
                'declaration_number',
                'authorize_with',
            ]);
    }

    #[Scope]
    public function doctor(Builder $query): Builder
    {
        return $query->whereEmployeeType(Role::DOCTOR);
    }

    /**
     * Scope to employees with is_active = true and, by default, status APPROVED.
     *
     * Declaration listing and synchronization must also recognize a doctor's employee record
     * after its status changes to REORGANIZED. Pass the target legal entity explicitly in
     * these workflows: when that entity is REORGANIZED, this scope accepts both APPROVED
     * and REORGANIZED employees. The is_active requirement applies in either case.
     *
     * Omitting the argument, or passing an entity with another status, keeps the original
     * APPROVED-only behavior. Medical record performer selection and authorization checks,
     * including forUserInLegalEntity(), intentionally omit it so this declaration-specific
     * exception does not make reorganized employees eligible for those operations.
     *
     * @param  Builder  $query
     * @param  LegalEntity|null  $legalEntity  Target entity for declaration listing or synchronization; omit for APPROVED-only selection.
     * @return Builder
     */
    #[Scope]
    protected function active(Builder $query, ?LegalEntity $legalEntity = null): Builder
    {
        $includeReorganized = $legalEntity?->isReorganized() ?? false;

        return $query->whereIn('status', $includeReorganized
            ? [Status::APPROVED, Status::REORGANIZED]
            : [Status::APPROVED])
            ->whereIsActive(true);
    }

    /**
     * Select the user's active OWNER positions across all parties in the legal entity.
     * Match employees.user_id directly; employee_users links do not grant OWNER access.
     * Require is_active = true and APPROVED status, also allowing REORGANIZED when the legal entity is reorganized.
     *
     * @param  Builder  $query
     * @param  int  $userId
     * @param  LegalEntity|null  $legalEntity  Null selects positions without a legal entity and requires APPROVED status.
     * @return Builder
     */
    #[Scope]
    protected function activeOwnerForUser(Builder $query, int $userId, ?LegalEntity $legalEntity): Builder
    {
        return $query->activeOwners($legalEntity)->whereUserId($userId);
    }

    /**
     * Rows of the position with the given eHealth id whose status and end date are unchanged since it was loaded.
     *
     * @param  Builder  $query
     * @param  Employee  $employee  Position loaded before the update.
     * @param  string  $uuid  Position id from the eHealth response.
     * @return Builder
     */
    #[Scope]
    protected function unchangedSinceLoaded(Builder $query, Employee $employee, string $uuid): Builder
    {
        return $query->whereKey($employee->id)
            ->whereUuid(strtolower($uuid))
            ->where('status', $employee->getRawOriginal('status'))
            ->where('end_date', $employee->getRawOriginal('end_date'));
    }

    /**
     * Scope to the APPROVED positions eHealth allows to deactivate, excluding OWNER and PHARMACY_OWNER.
     *
     * @param  Builder  $query
     * @return Builder
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-medical-service-provider-integration-layer/PATCH/api/employees/{id}/actions/deactivate
     */
    #[Scope]
    protected function availableForDeactivation(Builder $query): Builder
    {
        return $query->where('status', Status::APPROVED)
            ->whereNotIn('employee_type', [Role::OWNER->value, Role::PHARMACY_OWNER->value]);
    }

    #[Scope]
    protected function forParty(Builder $query, int $partyId): Builder
    {
        return $query->wherePartyId($partyId);
    }

    /**
     * Scope to the approved and still working employees the user works as in the legal entity.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function forUserInLegalEntity(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        return $query->forParty($user->partyId)->whereLegalEntityId($legalEntity->id)->active();
    }

    /**
     * Select candidates for login recovery. The latest approved request's revision distinguishes edits from creations.
     *
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @param  Builder<Employee>  $query
     * @param  Builder<EmployeeRequest>  $approvedRequests
     * @return Builder<Employee>
     */
    #[Scope]
    protected function forApprovedEditLogin(Builder $query, User $user, LegalEntity $legalEntity, Builder $approvedRequests): Builder
    {
        return $query->whereLegalEntityId($legalEntity->id)
            ->active($legalEntity)
            ->whereNotNull('party_id')
            ->whereIn('id', (clone $approvedRequests)
                ->whereEmail($user->email)
                ->where('sync_status', JobStatus::COMPLETED->value)
                ->select('employee_id'))
            ->where(fn(Builder $query) => $query->whereNull('user_id')
                // Sync may have retained the previous account until the new email's first login.
                ->orWhereHas('user', fn(Builder $account) => $account->whereKeyNot($user->id)
                    ->whereColumn('users.party_id', 'employees.party_id'))
                ->when($user->partyId === null, fn(Builder $query) => $query->orWhere('user_id', $user->id)));
    }

    public function scopeEmployeeInstance(Builder $query, int $userId, string $legalEntityUUID, array $roles, bool $isInclude = false): void
    {
        $query->whereHas('party.users', fn($q) => $q->where('users.id', $userId))
            ->where('legal_entity_uuid', $legalEntityUUID)
            ->when(
                $isInclude,
                fn($q) => $q->whereIn('employee_type', $roles),
                fn($q) => $q->whereNotIn('employee_type', $roles),
            );
    }

    /**
     * Scope to find employees matching the given types, status, user, legal entity, and optionally a party.
     *
     * @param  Builder  $query
     * @param  array  $employeeTypes
     * @param  string  $status
     * @param  int  $userId
     * @param  int  $legalEntityId
     * @param  int|null  $partyId
     * @return void
     */
    public function scopeIdentifyEmployee(Builder $query, array $employeeTypes, string $status, int $userId, int $legalEntityId, ?int $partyId): void
    {
        $query->whereIn('employee_type', $employeeTypes)
            ->where('status', $status)
            ->whereHas('party.users', fn($q) => $q->where('users.id', $userId))
            ->where('legal_entity_id', $legalEntityId)
            ->forParty($partyId);
    }

    /**
     * Scope to filter employees by a list of UUIDs.
     *
     * @param  Builder  $query
     * @param  array  $uuids
     * @return Builder
     */
    public function scopeFilterByUuids(Builder $query, array $uuids): Builder
    {
        return $query->whereIn('uuid', $uuids);
    }

    /**
     * Scope to the employees that may take part in providing a healthcare service.
     *
     * @param  Builder  $query
     * @param  int  $legalEntityId
     * @return Builder
     */
    #[Scope]
    protected function activeSpecialists(Builder $query, int $legalEntityId): Builder
    {
        return $query->whereLegalEntityId($legalEntityId)
            ->whereIn('employee_type', [Role::DOCTOR, Role::SPECIALIST, Role::ASSISTANT, Role::LABORANT])
            ->active()
            ->whereHas('specialities', static function (Builder $query) {
                $query->select('id')->whereSpecialityOfficio(true);
            })
            ->select(['id', 'uuid', 'party_id', 'position'])
            ->with('party:id,first_name,last_name,second_name');
    }

    #[Scope]
    protected function activeRecorders(Builder $query, int $legalEntityId): Builder
    {
        return $query->whereLegalEntityId($legalEntityId)
            ->whereIn('employee_type', [Role::OWNER, Role::ADMIN])
            ->active()
            ->with('party:id,first_name,last_name,second_name');
    }

    #[Scope]
    protected function contractors(Builder $query, int $legalEntityId): Builder
    {
        return $query->whereLegalEntityId($legalEntityId)
            ->whereIn('employee_type', [Role::OWNER, Role::ADMIN])
            ->active()
            ->with('party:id,first_name,last_name,second_name');
    }

    /**
     * Select active OWNER positions with a directly assigned user, newest first, across all parties in the legal entity.
     * Passing an ID keeps APPROVED-only selection; passing a reorganized LegalEntity also includes REORGANIZED positions.
     * Null selects APPROVED positions without a legal entity.
     *
     * @param  Builder  $query
     * @param  int|LegalEntity|null  $legalEntityId  An ID for APPROVED-only selection, or the model to use its reorganization status.
     * @return Builder
     */
    #[Scope]
    protected function activeOwners(Builder $query, int|LegalEntity|null $legalEntityId): Builder
    {
        $legalEntity = $legalEntityId instanceof LegalEntity ? $legalEntityId : null;
        $legalEntityId = $legalEntity instanceof LegalEntity ? $legalEntity->id : $legalEntityId;

        return $query->where('legal_entity_id', $legalEntityId)
            ->where('employee_type', Role::OWNER)
            ->active($legalEntity)
            ->whereNotNull('user_id')
            ->orderBy('inserted_at', 'desc');
    }

    /**
     * APPROVED OWNER positions of the legal entity, with or without a user.
     */
    #[Scope]
    protected function currentOwners(Builder $query, int $legalEntityId): Builder
    {
        return $query->where('legal_entity_id', $legalEntityId)
            ->where('employee_type', Role::OWNER)
            ->where('status', Status::APPROVED);
    }

    /**
     * Scope to get employees for a specific party within a legal entity.
     *
     * Falls back to the current legal entity and party if not provided.
     *
     * @param  Builder  $query
     * @param  int|null  $legalEntityId
     * @param  int|null  $partyId
     * @param  Status  $status
     * @return Builder
     */
    public function scopeGetEmployeesForParty(Builder $query, ?int $legalEntityId = null, ?int $partyId = null, Status $status = Status::APPROVED): Builder
    {
        $legalEntityId ??= legalEntity()->id ?? $this->legalEntityId;
        $partyId ??= $this->partyId;

        return $query->where('legal_entity_id', $legalEntityId)
            ->where('party_id', $partyId)
            ->where('status', $status);
    }

    /**
     * Scope to get employees for a specific legal entity via pivot table.
     *
     * Falls back to the current legal entity if not provided.
     *
     * @param  Builder  $query
     * @param  int|null  $legalEntityId
     * @return Builder
     */
    public function scopeGetEmployeesViaPivot(Builder $query, ?int $legalEntityId = null): Builder
    {
        $legalEntityId ??= legalEntity()->id ?? $this->legalEntityId;

        return $query
            ->where('legal_entity_id', $legalEntityId)
            ->whereHas('users');
    }

    /**
     * Scope to find an employee matching the given legal entity, type, position, and party.
     *
     * Used to check whether a duplicate employee record already exists before creating a new one.
     *
     * @param  Builder  $query
     * @param  string  $legalEntityUuid
     * @param  string  $employeeType
     * @param  string  $position
     * @param  int  $partyId
     * @return Builder
     */
    public function scopeMatchingEmployee(Builder $query, string $legalEntityUuid, string $employeeType, string $position, int $partyId): Builder
    {
        return $query
            ->where('legal_entity_uuid', $legalEntityUuid)
            ->where('employee_type', $employeeType)
            ->where('position', $position)
            ->where('party_id', $partyId);
    }

    /**
     * Check if the employee was created at or after the given time.
     *
     * Used to determine employees that should be available to a user based on their effective creation time.
     * Returns false when the employee's creation date is unknown.
     *
     * @param  string  $time  The reference time to compare against
     * @return bool
     */
    public function isCreatedAtOrAfter(string $time): bool
    {
        return $this->insertedAt !== null
            && Carbon::parse($this->insertedAt)->greaterThanOrEqualTo(Carbon::parse($time));
    }

    /**
     * Scope the employees the user may manage records through.
     * By default, those are the employees of the user themselves; when other employees of the legal entity
     * are allowed to manage episodes, those are all of its employees.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @return Builder
     */
    #[Scope]
    protected function manageableBy(Builder $query, User $user): Builder
    {
        return config('ehealth.episode.allow_other_le_employees_to_manage_episode')
            ? $query->whereLegalEntityId(legalEntity()->id)
            : $query->wherePartyId($user->partyId);
    }

    /**
     * Determine whether the user may manage a record through the care manager with the given UUID.
     * A record without a care manager came from the short sync and is treated as our own.
     *
     * @param  User  $user
     * @param  string|null  $careManagerId
     * @return bool
     */
    public static function managedByUser(User $user, ?string $careManagerId): bool
    {
        return $careManagerId === null
            || self::query()->manageableBy($user)->whereUuid($careManagerId)->exists();
    }

    /**
     * Whether the user still has another APPROVED employee of this type in the legal entity.
     */
    public function userHasOtherApprovedOfType(int $userId, int $legalEntityId): bool
    {
        $employeeType = $this->employeeType;

        if (!is_string($employeeType) || $employeeType === '') {
            return false;
        }

        return self::query()
            ->where('legal_entity_id', $legalEntityId)
            ->where('employee_type', $employeeType)
            ->whereKeyNot($this->id)
            ->where('status', Status::APPROVED->value)
            ->where(function (Builder $query) use ($userId) {
                $query->where('user_id', $userId)
                    ->orWhereHas('users', static fn(Builder $users) => $users->where('users.id', $userId));
            })
            ->exists();
    }

    /**
     * Condition codes per code system the employee is allowed to use, restricted by the employee type.
     * Key absent means no restriction; empty array means the system is forbidden; non-empty array lists the allowed codes.
     *
     * @return array
     */
    public function allowedConditionCodesBySystem(): array
    {
        $employeeTypeRestrictions = config("ehealth.condition.employee_type_conditions_allowed.$this->employeeType");

        if ($employeeTypeRestrictions === null) {
            return [];
        }

        return [
            'eHealth/ICD10_AM/condition_codes' => $employeeTypeRestrictions['eHealth/ICD10_AM/condition_codes'] ?? [],
            'eHealth/ICPC2/condition_codes' => $employeeTypeRestrictions['eHealth/ICPC2/condition_codes'] ?? [],
        ];
    }

    /**
     * ICD-10 AM condition codes reserved for specialities the employee does not hold as officio.
     * A code listed for several specialities stays allowed when the employee holds any of them.
     *
     * @return array
     */
    public function forbiddenIcd10ConditionCodes(): array
    {
        $specialityCodes = config('ehealth.condition.icd10_am_speciality_conditions_allowed', []);

        $heldSpecialities = $this->loadMissing('specialities')
            ->specialities
            ->where('specialityOfficio', true)
            ->pluck('speciality')
            ->all();

        $allowedCodes = collect($specialityCodes)->only($heldSpecialities)->flatten();

        return collect($specialityCodes)
            ->flatten()
            ->unique()
            ->diff($allowedCodes)
            ->values()
            ->all();
    }
}
