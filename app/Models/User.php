<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\EHealth\Services\TokenStorage;
use App\Auth\SessionBinder;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionType;
use App\Enums\EmployeeRole\Status as EmployeeRoleStatus;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\Person\Person;
use App\Models\Relations\Party;
use App\Models\Role as ModelsRole;
use BackedEnum;
use Closure;
use Database\Factories\UserFactory;
use Eloquence\Behaviours\HasCamelCasing;
use Exception;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements MustVerifyEmail, OAuthenticatable
{
    use HasApiTokens,
        HasCamelCasing,
        HasRoles,
        Notifiable {
            HasRoles::assignRole as assignRoleParent;                // Aliasing original assignRole
            HasRoles::syncPermissions as syncPermissionsParent;      // Aliasing original syncPermissions
            HasRoles::givePermissionTo as givePermissionToParent;    // Aliasing original givePermissionTo
            HasRoles::getAllPermissions as getAllPermissionsParent;  // Alias original getAllPermissions
        }
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    /**
     * Track if email verification was already sent
     */
    private static array $emailVerificationSent = [];

    /**
     * Cache role coverage by team, guard, effective permissions and assigned roles.
     * Any of these inputs can change within a request.
     *
     * @var array
     */
    protected array $allowedRolesCache = [];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'uuid',
        'email',
        'password',
        'secret_key',
        'party_id',
        'inserted_at',
        'must_change_password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'session_id',
        'two_factor_code'
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'two_factor_code_expires_at' => 'immutable_datetime',
        'must_change_password' => 'boolean'
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * The relationships that should always be loaded.
     *
     * @var array
     */
    protected $with = ['person'];

    /**
     * If User is able to consume multiple roles or permissions from different guards
     * this method helps make sure that User class's operate within all allowed guards defined in config/auth.php
     *
     * @return Collection
     */
    public function guardName(): Collection
    {
        return collect(array_keys((array)config('auth.guards')))->values();
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /**
     * The employees that belong to the user
     */
    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'employee_users', 'user_id', 'employee_id');
    }

    /**
     * Get the party that owns the user.
     *
     * @return BelongsTo
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /**
     * Get the active employee for the user in the current legal entity.
     *
     * @return Employee|null
     */
    public function activeEmployee(): ?Employee
    {
        if (!config('permission.teams')) {
            return $this->employees()->first();
        }

        $teamId = getPermissionsTeamId();

        if (!$teamId) {
            return null;
        }

        return $this->employees()
            ->where('legal_entity_id', $teamId)
            ->first();
    }

    public function activeDoctorEmployee(): ?Employee
    {
        if (!config('permission.teams')) {
            $doctor = $this->employees()->whereIn('employee_type', ['DOCTOR', 'SPECIALIST'])->first();

            return $doctor ?: $this->employees()->first();
        }

        $teamId = getPermissionsTeamId();

        if (!$teamId) {
            return null;
        }

        $doctor = $this->employees()
            ->where('legal_entity_id', $teamId)
            ->whereIn('employee_type', ['DOCTOR', 'SPECIALIST'])
            ->first();

        return $doctor ?: $this->employees()
            ->where('legal_entity_id', $teamId)
            ->first();
    }

    public function employeeRequests(): HasMany
    {
        return $this->hasMany(EmployeeRequest::class);
    }

    /**
     * This need to override because trait HasProfilePhoto was disabled to remove 'name' attribute calling.
     *
     * @return string
     */
    public function getProfilePhotoUrlAttribute(): string
    {
        return $this->profile_photo_path
            ? asset('storage/' . $this->profile_photo_path)
            : $this->defaultProfilePhotoUrl();
    }

    /**
     * Get email verified at timestamp in camelCase
     *
     * @return null|string
     */
    public function getEmailVerifiedAtAttribute(): ?string
    {
        return $this->attributes['email_verified_at'];
    }

    /**
     * This need to override because trait HasProfilePhoto was disabled to remove 'name' attribute calling.
     *
     * @return string
     */
    public function defaultProfilePhotoUrl(): string
    {
        return '';
    }

    /**
     * Find a user by their eHealth UUID who has at least one employee in the given Legal Entity.
     *
     * @param  string  $userUuid  The user's eHealth UUID (from access token)
     * @param  string  $legalEntityUuid  The Legal Entity UUID to check access against
     */
    public function scopeWithLegalEntityAccess(Builder $query, string $userUuid, string $legalEntityUuid): Builder
    {
        return $query
            ->where('uuid', $userUuid)
            ->whereExists(
                fn (QueryBuilder $q) => $q
                    ->from('employee_users')
                    ->join('employees', 'employees.id', '=', 'employee_users.employee_id')
                    ->whereColumn('employee_users.user_id', 'users.id')
                    ->where('employees.legal_entity_uuid', $legalEntityUuid)
            );
    }

    /**
     * Get ALL Legal Entities IDs available for this user
     *
     * @return Collection
     */
    public function accessibleLegalEntities(): Collection
    {
        return $this->party?->employees()
            ->with('legalEntity')
            ->get()
            ->unique('legal_entity_id')
            ->pluck('legal_entity_id') ?? collect();
    }

    /**
     * Scope a query to users related to a given party (direct or via employee_users pivot).
     *
     * @param  Builder  $query
     * @param  int|null  $partyId
     * @param  int|null  $legalEntityId
     * @return Builder
     */
    public function scopeAllRelated(Builder $query, ?int $partyId = null, ?int $legalEntityId = null): Builder
    {
        $partyId ??= $this->partyId;
        $legalEntityId ??= legalEntity()->id ?? $this->legalEntityId;

        return $query
            ->where('party_id', $partyId)
            ->where(function (Builder $q) use ($partyId, $legalEntityId) {
                $employeeBase = Employee::getEmployeesForParty(legalEntityId: $legalEntityId, partyId: $partyId);
                $employeeBaseReorganized = Employee::getEmployeesForParty(
                    legalEntityId: $legalEntityId,
                    partyId: $partyId,
                    status: Status::REORGANIZED
                );

                // Users linked via direct employee.user_id column
                $q->whereIn('id', $employeeBase->whereNotNull('user_id')->select('user_id'))
                    ->orWhereIn('id', $employeeBaseReorganized->whereNotNull('user_id')->select('user_id'))
                    // Users linked via employee_users pivot
                    // NOTE: about reuse of $employeeBase. At the first glance it can be done with mergeConstraintsFrom(),
                    // but trying to reuse the base query directly with methods like mergeConstraintsFrom()
                    // won't work cleanly since that's not a standard Laravel approach.
                    // The simplest solution is to just duplicate the conditions in the orWhereHas callback
                    // rather than trying to extract them into a reusable query builder instance.
                    ->orWhereHas(
                        'employees',
                        fn (Builder $q1) => $q1
                            ->where('party_id', $partyId)
                            ->where('legal_entity_id', $legalEntityId)
                            ->whereIn('status', [Status::APPROVED, Status::REORGANIZED])
                    );
            })
            ->distinct();
    }

    /**
     * Retrieve current role scopes allowed for the selected legal entity type.
     *
     * @return string The concatenated string of user's scopes
     */
    public function getScopes(): string
    {
        // Scopes saved from an older token must not restore permissions removed from the user's roles.
        // The first guard filter checks roles. After flatMap, the second checks permissions.
        // Both are needed because legacy links can connect roles and permissions from different guards.
        // These filters operate on loaded collections and do not issue additional SQL queries.
        $roleScopes = $this->loadMissing('roles.permissions')->roles
            ->whereIn('guard_name', activeGuards())
            ->flatMap(fn (ModelsRole $role) => $role->permissions)
            ->whereIn('guard_name', activeGuards())
            ->pluck('name');

        return $this->getAllPermissions()->pluck('name')->intersect($roleScopes)->unique()->join(' ');
    }

    /**
     * Permission names allowed for the active team's LegalEntity type.
     *
     * @return Collection<int, string>
     */
    protected function allowedPermissionNamesForCurrentTeam(): Collection
    {
        if (!config('permission.teams')) {
            return Permission::query()->pluck('name')->unique();
        }

        $teamId = getPermissionsTeamId();

        if (!$teamId) {
            return collect();
        }

        $guard = Auth::getDefaultDriver();

        return cache()->memo()->remember(
            "allowed_permissions:$teamId:$guard",
            now()->addMinutes(5),
            function () use ($teamId, $guard) {
                $typeId = cache()->memo()->remember("le_type:$teamId", now()->addMinutes(5), function () use ($teamId) {
                    $status = LegalEntity::whereKey($teamId)->value('status') ?? '';

                    if ($status === Status::REORGANIZED->value) {
                        return LegalEntityType::whereName(LegalEntity::TYPE_MSP_LIMITED)->value('id');
                    }

                    return LegalEntity::whereKey($teamId)->value('legal_entity_type_id');
                });

                if (!$typeId) {
                    return collect();
                }

                return Permission::whereGuardName($guard)
                    ->whereHas('legalEntityTypes', fn (Builder $query) => $query->where('legal_entity_type_id', $typeId))
                    ->pluck('name')
                    ->unique();
            }
        );
    }

    /**
     * Override: return all permissions filtered by current team's LegalEntity type
     * (MSP_LIMITED when status is REORGANIZED). This wraps the original
     * HasRoles::getAllPermissions and applies a type whitelist intersection.
     */
    public function getAllPermissions(): Collection
    {
        // Base union of direct + role permissions from Spatie
        $all = $this->getAllPermissionsParent();

        if (!config('permission.teams')) {
            return $all;
        }

        $teamId = getPermissionsTeamId();

        if (!$teamId) {
            return $all;
        }

        $guard = Auth::getDefaultDriver();

        $allowedNames = $this->allowedPermissionNamesForCurrentTeam();

        if ($allowedNames->isEmpty()) {
            return $all->where(fn () => false);
        }

        return $all->filter(fn ($perm) => $allowedNames->contains($perm->name))->values();
    }

    /**
     * Whether an assistant is the only role the user signed in with that records medical events.
     *
     * @return bool
     */
    public function isAssistantOnly(): bool
    {
        $recordingRoles = $this->allowedRoles->intersect(
            array_keys(config('ehealth.encounter.performer_employee_types', []))
        );

        return $recordingRoles->count() === 1 && $recordingRoles->first() === Role::ASSISTANT->value;
    }

    /**
     * Get employee by priority with encounter:write permission.
     * When $encounterClass is provided, only roles allowed for that class are considered.
     *
     * @param  string|null  $encounterClass
     * @return Employee|null
     */
    public function getEncounterWriterEmployee(?string $encounterClass = null): ?Employee
    {
        $roles = [Role::DOCTOR, Role::SPECIALIST, Role::ASSISTANT, Role::MED_COORDINATOR];

        if ($encounterClass !== null) {
            $allowedTypes = collect(config('ehealth.encounter.performer_employee_classes'))
                ->filter(fn (array $classes) => in_array($encounterClass, $classes, true))
                ->keys()
                ->all();

            $roles = array_values(
                array_filter(
                    $roles,
                    static fn (Role $role) => in_array($role->value, $allowedTypes, true)
                )
            );
        }

        return $this->getWriterEmployeeByRolePriority(...$roles);
    }

    /**
     * Get employee by priority with diagnostic_report:write permission.
     *
     * @return Employee|null
     */
    public function getDiagnosticReportWriterEmployee(): ?Employee
    {
        return $this->getWriterEmployeeByRolePriority(Role::DOCTOR, Role::SPECIALIST, Role::ASSISTANT, Role::LABORANT);
    }

    /**
     * Get employee by priority with procedure:write permission.
     *
     * @return Employee|null
     */
    public function getProcedureWriterEmployee(): ?Employee
    {
        return $this->getWriterEmployeeByRolePriority(Role::DOCTOR, Role::SPECIALIST, Role::ASSISTANT);
    }

    /**
     * Get employee by priority with care_plan:write permission.
     *
     * eHealth requires the care plan author to have an active employee_role linking them to a
     * healthcare_service whose providing_condition exactly matches the care plan's terms_of_service
     * (see "Employee does not have active role that correspond to the submitted terms of service").
     * When $termsOfService is given, we prefer the employee (among this user's DOCTOR/SPECIALIST
     * employees) that actually has such a matching active role, instead of blindly taking the first
     * one by role priority.
     *
     * @param  string|null  $termsOfService  PROVIDING_CONDITION code (OUTPATIENT/INPATIENT/FIELD) the
     *                                       care plan is being submitted with.
     * @return Employee|null
     */
    public function getCarePlanWriterEmployee(?string $termsOfService = null): ?Employee
    {
        $candidates = $this->getWriterEmployeeCandidates(Role::DOCTOR, Role::SPECIALIST);

        if ($termsOfService === null) {
            return $candidates->first();
        }

        return $this->findEmployeeWithActiveRoleForProvidingCondition($candidates, $termsOfService)
            ?? $candidates->first();
    }

    /**
     * Find, among the given employees, the first one holding an active employee_role whose
     * healthcare_service.providing_condition matches $providingCondition.
     *
     * @param  Collection<int, Employee>  $employees
     */
    private function findEmployeeWithActiveRoleForProvidingCondition(
        Collection $employees,
        string $providingCondition
    ): ?Employee {
        if ($employees->isEmpty()) {
            return null;
        }

        $employeeIdsWithMatchingRole = EmployeeRole::query()
            ->whereIn('employee_id', $employees->pluck('id'))
            ->where('status', EmployeeRoleStatus::ACTIVE)
            ->where('is_active', true)
            ->whereHas(
                'healthcareService',
                fn (Builder $query) => $query
                    ->where('providing_condition', $providingCondition)
                    ->where('is_active', true)
            )
            ->pluck('employee_id')
            ->all();

        return $employees->first(
            fn (Employee $employee) => in_array($employee->id, $employeeIdsWithMatchingRole, true)
        );
    }

    /**
     * Employee this user would author a medical conclusion as.
     *
     * Candidates are this party's DOCTOR/SPECIALIST records in the current legal entity
     * — login merges every role's scopes, so the session is not a single employee.
     * When a type is given, only the roles TV 3.8 permits for that conclusion here
     * are considered.
     *
     * A birth conclusion is further restricted by position
     * (EMAL_VALIDATION_AUTHOR_CATEGORIES_BY_POSITION: P5, P6, P8, P34, P103). Among
     * those, an employee linked to this user is preferred so a pediatrician login is
     * not overwritten by an earlier endocrinologist record on the same party.
     */
    public function getCompositionAuthorEmployee(?CompositionType $type = null): ?Employee
    {
        return $this->getCompositionAuthorEmployees($type)->first();
    }

    /** @return Collection<int, Employee> */
    public function getCompositionAuthorEmployees(?CompositionType $type = null): Collection
    {
        $roles = $type === null
            ? [Role::DOCTOR, Role::SPECIALIST]
            : $type->allowedAuthorRoles(legalEntity()?->type?->name);

        if ($roles === []) {
            return collect();
        }

        $candidates = $this->getWriterEmployeeCandidates(...$roles);
        $linked = $this->linkedEmployeesAmong($candidates);
        $pool = $linked->concat($candidates)->unique('id')->values();

        if ($type === CompositionType::NEWBORN) {
            $allowedPositions = CompositionCategory::LIVE_BIRTH->allowedAuthorPositions();
            $pool = $this->employeesWithAuthorPositions($pool, $allowedPositions);
        }

        return $pool;
    }

    /**
     * Every employee of this user that may act on a medical conclusion here.
     *
     * Authorship is compared against all of them, because the conclusion may have been
     * authored under a different one of this user's roles than the one currently in play.
     *
     * @return array<int, string>
     */
    public function getCompositionEmployeeUuids(): array
    {
        return $this->getWriterEmployeeCandidates(Role::DOCTOR, Role::SPECIALIST)
            ->pluck('uuid')
            ->filter()
            ->all();
    }

    /**
     * Get main speciality for this user within a legal entity.
     *
     * @param  LegalEntity  $legalEntity
     * @return Collection<int, string>
     */
    public function getMainSpeciality(LegalEntity $legalEntity): Collection
    {
        return $this->employees()
            ->whereLegalEntityId($legalEntity->id)
            ->get()
            ->loadMissing('specialities')
            ->flatMap->specialities
            ->where('speciality_officio', true)
            ->pluck('speciality');
    }

    /**
     * OVERRIDE: the parent method.
     * Send the email verification notification with error handling.
     *
     * @return void
     */
    public function sendEmailVerificationNotification(): void
    {
        // Check if we already sent verification to this email in this request
        $emailKey = $this->email . '_' . $this->id;

        // Already sent, skipping
        if (isset(self::$emailVerificationSent[$emailKey])) {
            return;
        }

        try {
            parent::sendEmailVerificationNotification();

            // Mark as sent
            self::$emailVerificationSent[$emailKey] = true;
        } catch (Exception $err) {
            Log::error('EmailVerification Error:', ['error' => $err->getMessage(), 'user_email' => $this->email]);

            throw new Exception(__("Cannot send verification email to the user"));
        }
    }

    /**
     * Get the scopes granted to this account in the current eHealth session.
     * An empty list grants no scopes. Null leaves other accounts and local checks unchanged.
     *
     * @return list<string>|null
     */
    public function currentEHealthScopes(): ?array
    {
        if ($this->getKey() === null || Auth::guard('ehealth')->id() !== $this->getKey()) {
            return null;
        }

        $storage = app(TokenStorage::class);

        return $storage->hasBearerToken() ? $storage->getTokenScopes() : null;
    }

    /**
     * Get the roles the user is allowed to hold, based on their directly assigned permissions.
     *
     * A role is considered "allowed" when:
     * - Its full permission set is covered by direct permissions and, during eHealth login, session scopes.
     * - The user is actually assigned that role (model_has_roles).
     *
     * Accessible as a property: $user->allowedRoles
     *
     * @return Collection<int, string> Role names
     */
    public function getAllowedRolesAttribute(): Collection
    {
        $scopes = $this->currentEHealthScopes();
        $guard = $scopes !== null ? 'ehealth' : Auth::getDefaultDriver();
        $teamId = getPermissionsTeamId();

        // Direct permissions from model_has_permissions only
        $permissions = $this->getDirectPermissions()->pluck('name')->unique();

        if ($scopes !== null) {
            $permissions = $permissions->intersect($scopes);
        }

        // Roles actually assigned to the user (model_has_roles)
        $modelAllowedRoles = $this->roles->where('guard_name', $guard)->pluck('name')->unique();

        $cacheKey = serialize([$teamId, $guard, $scopes !== null, $permissions->all(), $modelAllowedRoles->all()]);

        if (isset($this->allowedRolesCache[$cacheKey])) {
            return $this->allowedRolesCache[$cacheKey];
        }

        // Roles whose full permission set fits within those direct permissions
        $possibleAllowedRoles = ModelsRole::coveredByPermissions($permissions)
            ->when($scopes !== null, fn (Builder $query) => $query->where('guard_name', $guard))
            ->whereHas('permissions') // only consider roles that actually have permissions
            ->get()
            ->pluck('name')
            ->unique();

        // Intersection: roles the user HAS that are also justified by their direct permissions
        return $this->allowedRolesCache[$cacheKey] = $possibleAllowedRoles->intersect($modelAllowedRoles)->values();
    }

    /**
     * Determine if the user holds ALL of the given role(s), each justified by their direct permissions.
     *
     *
     * @param  string|BackedEnum|array<string|BackedEnum>  $roles  Single role or array of roles
     */
    public function hasAllowedRole(string|BackedEnum|array $roles, bool $exactMatch = false): bool
    {
        $names = collect(is_array($roles) ? $roles : [$roles])
            ->map(fn ($role) => $role instanceof BackedEnum ? $role->value : $role);

        $allowedRoles = $this->allowedRoles;

        return $exactMatch
            ? $names->every(fn ($name) => $allowedRoles->contains($name)) // Return TRUE if user has assigned to ALL of incoming roles
            : $names->contains(fn ($name) => $allowedRoles->contains($name)); // Return TRUE if user is assigned to at least of the ONE of incoming roles
    }

    /**
     * Whether the user holds an elevated employee-management role in the current legal entity.
     *
     * The employee registry (3.23.1.1 / 3.23.3) accepts an assigned Spatie role
     * outside eHealth. During an eHealth session its scopes must also be granted.
     *
     * @return bool
     */
    public function hasElevatedEmployeeRole(): bool
    {
        $roles = [Role::ADMIN, Role::HR, Role::OWNER, Role::PHARMACY_OWNER];

        return $this->hasAllowedRole($roles)
            || ($this->currentEHealthScopes() === null
                && $this->hasRole(array_map(static fn (Role $role) => $role->value, $roles)));
    }

    /**
     * Get employee by priority with specific write permission. Example: procedure:write.
     *
     * @param  Role  ...$priorityRoles  Ordered role from most valuable to least
     * @return Employee|null
     */
    protected function getWriterEmployeeByRolePriority(Role ...$priorityRoles): ?Employee
    {
        return $this->getWriterEmployeeCandidates(...$priorityRoles)->first();
    }

    /**
     * Employees in $candidates that belong to this user (pivot or employees.user_id).
     *
     * @param  Collection<int, Employee>  $candidates
     * @return Collection<int, Employee>
     */
    private function linkedEmployeesAmong(Collection $candidates): Collection
    {
        if ($candidates->isEmpty()) {
            return $candidates;
        }

        $legalEntityId = legalEntity()?->id;

        if ($legalEntityId === null) {
            return $candidates;
        }

        $linkedIds = $this->employees()
            ->where('employees.legal_entity_id', $legalEntityId)
            ->pluck('employees.id')
            ->merge(
                Employee::query()
                    ->where('user_id', $this->id)
                    ->where('legal_entity_id', $legalEntityId)
                    ->pluck('id')
            )
            ->unique()
            ->all();

        return $candidates
            ->filter(static fn (Employee $employee): bool => in_array($employee->id, $linkedIds, true))
            ->values();
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  list<string>  $positions
     * @return Collection<int, Employee>
     */
    private function employeesWithAuthorPositions(Collection $employees, array $positions): Collection
    {
        return $employees
            ->filter(static fn (Employee $employee): bool => in_array(
                (string) $employee->position,
                $positions,
                true
            ))
            ->values();
    }

    /**
     * Get all of this user's employees (within the current legal entity) matching any of the given
     * roles, ordered by role priority (most valuable role first). A single-role login limits them
     * to the employees of the login role when that role is one of the given roles.
     *
     * @param  Role  ...$priorityRoles  Ordered role from most valuable to least
     * @return Collection<int, Employee>
     */
    protected function getWriterEmployeeCandidates(Role ...$priorityRoles): Collection
    {
        $roleValues = array_map(static fn (Role $role) => $role->value, $priorityRoles);
        $loginRole = session('single_role_login');
        $roleValues = in_array($loginRole, $roleValues, true) ? [$loginRole] : $roleValues;

        $employees = $this->party?->employees()
            ->whereLegalEntityId(legalEntity()->id)
            ->whereStatus(Status::APPROVED)
            ->whereIsActive(true)
            ->where(
                static fn (Builder $query): Builder => $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>', today())
            )
            ->whereIn('employee_type', $roleValues)
            ->get([
                'id',
                'uuid',
                'party_id',
                'employee_type',
                'position',
                'division_id',
                'division_uuid',
                'legal_entity_id',
                'legal_entity_uuid',
            ])
            ->each(fn (Employee $employee) => $employee->setRelation('party', $this->party));

        return ($employees ?? collect())->sortBy(
            fn (Employee $employee) => array_search($employee->employeeType, $roleValues, true)
        )->values();
    }

    /**
     * Type-aware syncPermissions that respects current team (legal_entity_id) and the
     * LegalEntity type -> Permission pivot (legal_entity_type_permissions).
     *
     * Contract:
     * - Inputs: strings|arrays|Permission models, variadic, nested arrays allowed
     * - Behavior: intersect incoming with permissions allowed by user's roles for current team
     *   AND allowed by the LegalEntity type of that team
     * - Fallback: if teams disabled or team/type/roles missing, sync to []
     */
    public function syncPermissions(...$permissions)
    {
        // If teams are disabled, fallback to original behavior
        if (!config('permission.teams')) {
            return $this->syncPermissionsAtomically(...$permissions);
        }

        $teamId = getPermissionsTeamId();

        // Team context is mandatory when teams are enabled
        if (!$teamId) {
            // Calling original syncPermissions with empty set
            return $this->syncPermissionsAtomically([]);
        }

        // Normalize inputs to unique, non-empty permission names (strings):
        // - Accept strings, arrays, variadic args, Permission models, and numeric IDs
        // - Flatten nested arrays, map models to their names, resolve numeric ids to names, remove empties & duplicates
        $incoming = collect($permissions)
            ->flatten()
            ->map(function ($p) {
                if ($p instanceof Permission) {
                    return $p->name;
                }

                if (is_int($p) || (is_string($p) && ctype_digit($p))) {
                    $perm = Permission::query()->find((int)$p);

                    return $perm?->name;
                }

                return (string)$p;
            })
            ->filter()
            ->unique();

        // Calling original syncPermissions with empty set
        if ($incoming->isEmpty()) {
            return $this->syncPermissionsAtomically([]);
        }

        // Allowed permissions for those roles AND for this LegalEntity type
        $allowed = $this->getAllPermissions()->pluck('name')->unique();

        // Intersect incoming with allowed
        $filtered = $incoming->intersect($allowed)->values()->all();

        // Delegate to original syncPermissions for the filtered set
        $result = $this->syncPermissionsAtomically($filtered);

        // Refresh caches and relations
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->unsetRelation('permissions');

        return $result;
    }

    /**
     * Serialize permission replacement for the same user across login requests and queued jobs.
     *
     * @param mixed ...$permissions
     * @return static
     */
    protected function syncPermissionsAtomically(...$permissions): static
    {
        if (!$this->exists) {
            return $this->syncPermissionsParent(...$permissions);
        }

        return $this->withPermissionLock(function () use ($permissions): static {
            // Read current roles after locking so a pending sync cannot reuse roles already revoked.
            $this->unsetRelation('roles')->unsetRelation('permissions');

            return $this->syncPermissionsParent(...$permissions);
        });
    }

    /**
     * Revoke the owner roles and remove direct permissions unsupported by the remaining roles in the current team.
     * Read the current team roles under the same lock used for role assignment.
     *
     * @return void
     */
    public function revokeOwnerAccess(): void
    {
        $this->revokeEmployeeRoles([Role::OWNER->value, Role::REORGANIZATION_OWNER->value]);
    }

    /**
     * Remove obsolete employee roles for active guards under the same lock as role assignment.
     * Keep direct permissions supported by another role in the current legal entity.
     * End a former owner's prior session for this legal entity when owner access is removed.
     *
     * @param  list<string>  $roleNames
     * @return void
     */
    public function revokeEmployeeRoles(array $roleNames): void
    {
        if (!$this->exists || $roleNames === []) {
            return;
        }

        $this->withPermissionLock(function () use ($roleNames): void {
            $obsoleteRoles = $this->load('roles')->roles
                ->whereIn('guard_name', activeGuards())
                ->whereIn('name', $roleNames);

            if ($obsoleteRoles->isEmpty()) {
                return;
            }

            $this->removeRole($obsoleteRoles);

            if ($obsoleteRoles->whereIn('name', [Role::OWNER->value, Role::REORGANIZATION_OWNER->value])->isNotEmpty()
                && getPermissionsTeamId()
            ) {
                app(SessionBinder::class)->revokeOwnerSession($this, (int) getPermissionsTeamId());
            }
            $this->load('roles.permissions', 'permissions');

            $supportedPermissionIds = $this->roles
                ->flatMap(fn (ModelsRole $role) => $role->permissions->where('guard_name', $role->guard_name))
                ->pluck('id');

            $unsupported = $this->permissions->whereNotIn('id', $supportedPermissionIds);

            if (!\in_array(Role::OWNER->value, $roleNames, true)) {
                // Staff reconciliation only withdraws permissions supplied by the removed roles.
                $removedPermissionIds = $obsoleteRoles->load('permissions')
                    ->flatMap(fn (ModelsRole $role) => $role->permissions->where('guard_name', $role->guard_name))
                    ->pluck('id');
                $unsupported = $unsupported->whereIn('id', $removedPermissionIds);
            }

            $unsupportedPermissionIds = $unsupported->modelKeys();

            if ($unsupportedPermissionIds !== []) {
                $this->permissions()->detach($unsupportedPermissionIds);
                $this->unsetRelation('permissions');
                $this->forgetWildcardPermissionIndex();
            }

            $this->allowedRolesCache = [];
        });
    }

    /**
     * Serialize changes to roles and direct permissions for the same user.
     *
     * @template TResult
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    protected function withPermissionLock(Closure $callback): mixed
    {
        // Spatie replaces permissions by deleting existing pivot rows and then inserting new ones.
        // Login requests and queued synchronization jobs can otherwise interleave these operations
        // for the same user and attempt to insert duplicate model_has_permissions keys.
        //
        // Every synchronization through this helper locks the same user row before changing
        // role or permission links. Another synchronization for this user waits until the transaction
        // commits or rolls back. Locking the user also works when no role or permission links exist yet.
        // The transaction restores the previous permissions if replacement fails; a transaction
        // without this shared row lock would not prevent concurrent replacements.
        return DB::transaction(function () use ($callback) {
            // Execute the query to acquire the lock; its result is intentionally unused.
            // Avoid eager loading relationships and fail if the user no longer exists.
            $this->newModelQuery()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            return $callback();
        });
    }

    /**
     * Override: type- and team-aware givePermissionTo for direct user permissions.
     * Only grants permissions that are in the intersection of:
     * - role_has_permissions for user's roles on current team, and
     * - legal_entity_type_permissions for the current team's LegalEntity type,
     * filtered by the user's default guard.
     *
     * If teams are disabled, fallback to original behavior.
     * If team/type/roles are missing, no-op (safe default).
     */
    public function givePermissionTo(...$permissions)
    {
        if (!config('permission.teams')) {
            // Teams are disabled: fallback to original behavior
            return $this->givePermissionToParent(...$permissions);
        }

        $teamId = getPermissionsTeamId();

        // If no active team than do not grant
        if (!$teamId) {
            return $this;
        }

        // Normalize inputs to unique, non-empty permission names (strings):
        // - Accept strings, arrays, variadic args, Permission models, and numeric IDs
        // - Flatten nested arrays, map models to their names, resolve numeric ids to names, remove empties & duplicates
        $incoming = collect($permissions)
            ->flatten()
            ->map(function ($p) {
                if ($p instanceof Permission) {
                    return $p->name;
                }

                if (is_int($p) || (is_string($p) && ctype_digit($p))) {
                    $perm = Permission::find((int)$p);

                    return $perm?->name;
                }

                return (string)$p;
            })
            ->filter()
            ->unique();

        // If no valid permissions were found, return $this
        if ($incoming->isEmpty()) {
            return $this;
        }

        // Allowed names by role+type whitelist intersection for this guard
        $allowed = $this->getAllPermissions()->pluck('name')->unique();

        $toGrant = $incoming->intersect($allowed)->values()->all();

        // If nothing to grant after filtering
        if (empty($toGrant)) {
            return $this;
        }

        // Delegate to original givePermissionTo for the filtered set
        $result = $this->givePermissionToParent($toGrant);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->unsetRelation('permissions');

        return $result;
    }

    /**
     * Assign role(s) to the user for the current team, validating against Legal Entity type.
     * Throws disallowed   ArgumentException if attempting to assign a role not allowed for the team's type.
     * Falls back to original behavior when teams are disabled.
     *
     * @param  mixed  ...$roles  role names or Role models (variadic or arrays)
     * @return static
     */
    public function assignRole(...$roles): static
    {
        if (!config('permission.teams')) {
            // Teams are disabled: fallback to original behavior
            return $this->assignRolesAtomically(...$roles);
        }

        $teamId = getPermissionsTeamId();

        if (!$teamId) {
            throw new InvalidArgumentException('No active legal entity (team) context for role assignment.');
        }

        /**
         * Collection of role IDs assigned to the user for the current team (legal entity).
         *
         * @var string $typeName // Legal Entity type name for the current team or empty string
         */
        $typeName = (legalEntity() ?? LegalEntity::find($teamId))
            ->loadMissing('type')
            ->type
            ->name ?? '';

        $allowedRoles = collect((array)config('ehealth.legal_entity_employee_types.' . $typeName))
            ->filter(fn ($role) => is_string($role) && $role !== '')
            ->unique()
            ->values();

        // Normalize requested roles to names
        $requested = collect($roles)
            ->flatten()
            ->map(function ($role) {
                if ($role instanceof SpatieRole) {
                    return $role->name;
                }
                if ($role instanceof BackedEnum) {
                    return $role->value;
                }

                return (string)$role;
            })
            ->filter() // remove empty strings
            ->unique()
            ->values();

        // If nothing to assign
        if ($requested->isEmpty()) {
            return $this;
        }

        // Roles not allowed for this LE type
        $disallowed = $requested->diff($allowedRoles)->values();

        if ($disallowed->isNotEmpty()) {
            Log::warning('AssignRole skipped roles not allowed for legal entity type', [
                'user_id' => $this->getKey(),
                'team_id' => $teamId,
                'legal_entity_type' => $typeName,
                'disallowed_roles' => $disallowed->all()
            ]);
        }

        $validRoles = $requested->intersect($allowedRoles)->values();

        // If nothing to assign after filtering
        if ($validRoles->isEmpty()) {
            return $this;
        }

        // Get current guard
        $guard = Auth::getDefaultDriver();

        // Resolve Role models for current request guard
        $roleModels = SpatieRole::whereIn('name', $validRoles)
            ->where('guard_name', $guard)
            ->get()
            ->all();

        if (empty($roleModels)) {
            return $this;
        }

        // Delegate to trait with filtered and valid roles
        $result = $this->assignRolesAtomically($roleModels);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $result;
    }

    /**
     * Assign roles under the user lock when the user already exists.
     *
     * @param  mixed  ...$roles
     * @return static
     */
    protected function assignRolesAtomically(...$roles): static
    {
        if (!$this->exists) {
            return $this->assignRoleParent(...$roles);
        }

        return $this->withPermissionLock(function () use ($roles): static {
            $this->unsetRelation('roles');

            return $this->assignRoleParent(...$roles);
        });
    }

    /**
     * Check local permissions within the scopes of the current eHealth session.
     *
     * @param  string|int|Permission|BackedEnum  $permission
     * @param  string|null  $guardName
     * @return bool
     */
    public function hasPermissionTo(string|int|Permission|BackedEnum $permission, ?string $guardName = null): bool
    {
        $guardName = $guardName ?: $this->getDefaultGuardName();

        // If wildcard support is configured, delegate to wildcard check
        if ($this->getWildcardClass()) {
            return $this->hasWildcardPermission($permission, $guardName);
        }

        // Normalize to Permission model via Spatie filterPermission().
        // If permission does not exist, just return false.
        try {
            $permModel = $this->filterPermission($permission, $guardName);
            $name = $permModel->name;
        } catch (PermissionDoesNotExist) {
            return false;
        }

        // Role synchronization can expand the next login request while the current token stays unchanged.
        // For example, in a PRIMARY_CARE legal entity:
        // 1. A RECEPTIONIST signs in and receives a token with 28 scopes.
        // 2. A background sync assigns the HR role to the same user.
        // 3. getScopes() now returns 39 scopes for the next combined login.
        // 4. The current token still grants only the original 28 scopes.
        // Deny new permissions until eHealth grants the corresponding scopes,
        // even if the role is already assigned locally.
        $scopes = $this->currentEHealthScopes();

        if ($scopes !== null && !\in_array($name, $scopes, true)) {
            return false;
        }

        // If user is in the "single role login" state with a temporary role, only check direct permissions
        if (session('single_role_login')) {
            return $this->getDirectPermissions()
                ->pluck('name')
                ->contains($name);
        }

        // Check against filtered union of user's permissions (direct + via roles),
        // already constrained by LegalEntity type and current guard in getAllPermissions()
        return $this->getAllPermissions()->pluck('name')->unique()->contains($name);
    }
}
