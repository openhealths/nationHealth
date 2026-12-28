<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Composition\CompositionType;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Enums\JobStatus;
use App\Models\Relations\Phone;
use App\Models\Relations\Address;
use App\Models\Employee\Employee;
use App\Casts\LegalEntityArchiveCast;
use Illuminate\Database\Eloquent\Model;
use Database\Factories\LegalEntityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Employee\EmployeeRequest;
use Eloquence\Behaviours\HasCamelCasing;
use App\Models\Contracts\ContractRequest;
use Illuminate\Database\Eloquent\Builder;
use App\Casts\LegalEntityAccreditationCast;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Facades\Schema;
use Override;

class LegalEntity extends Model
{
    /** @use HasFactory<LegalEntityFactory> */
    use HasFactory;
    use HasCamelCasing;

    public const string TYPE_MSP = 'MSP';
    public const string TYPE_MSP_LIMITED = 'MSP_LIMITED';
    public const string TYPE_MIS = 'MIS';
    public const string TYPE_NHS = 'NHS';
    public const string TYPE_PHARMACY = 'PHARMACY';
    public const string TYPE_EMERGENCY = 'EMERGENCY';
    public const string TYPE_OUTPATIENT = 'OUTPATIENT';
    public const string TYPE_PRIMARY_CARE = 'PRIMARY_CARE';
    public const string TYPE_MSP_PHARMACY = 'MSP_PHARMACY';

    public const string ENTITY_DIVISION = 'division_';
    public const string ENTITY_HEALTHCARE_SERVICE = 'hcs_';
    public const string ENTITY_EMPLOYEE = 'employee_';
    public const string ENTITY_EMPLOYEE_ROLE = 'employee_role_';
    public const string ENTITY_EMPLOYEE_REQUEST = 'employee_request_';
    public const string ENTITY_EMPLOYEE_REQUEST_FULL = 'employee_request_full_';
    public const string ENTITY_LICENSE = 'license_';
    public const string ENTITY_CONTRACT = 'contract_';
    public const string ENTITY_CONTRACT_REQUEST = 'contract_request_';
    public const string ENTITY_DECLARATION = 'declaration_';
    public const string ENTITY_DECLARATION_REQUEST = 'declaration_request_';
    public const string ENTITY_EQUIPMENT = 'equipment_';
    public const string ENTITY_EPISODE = 'episode_';
    public const string ENTITY_ENCOUNTER = 'encounter_';
    public const string ENTITY_CARE_PLAN = 'care_plan_';
    public const string ENTITY_CLINICAL_IMPRESSION = 'clinical_impression_';
    public const string ENTITY_IMMUNIZATION = 'immunization_';
    public const string ENTITY_OBSERVATION = 'observation_';
    public const string ENTITY_CONDITION = 'condition_';
    public const string ENTITY_DIAGNOSTIC_REPORT = 'diagnostic_report_';
    public const string ENTITY_PROCEDURE = 'procedure_';
    public const string ENTITY_DEVICE = 'device_';
    public const string ENTITY_SPECIMEN = 'specimen_';
    public const string ENTITY_DETECTED_ISSUE = 'detected_issue_';
    public const string ENTITY_DEVICE_ASSOCIATION = 'device_association_';
    public const string ENTITY_DEVICE_DISPENSE = 'device_dispense_';
    public const string ENTITY_APPROVAL = 'approval_';
    public const string ENTITY_CONNECTION = 'connection_';
    public const string ENTITY_CONNECTION_CLIENT = 'connection_client_';

    protected $fillable = [
        'uuid',
        'accreditation',
        'archive',
        'beneficiary',
        'edr',
        'edr_verified',
        'edrpou',
        'email',
        'inserted_at',
        'inserted_by',
        'is_active',
        'nhs_comment',
        'nhs_reviewed',
        'nhs_verified',
        'receiver_funds_code',
        'residence_address',
        'status',
        'updated_at',
        'updated_by',
        'website',
        'client_id',
        'client_secret',
        'ehealth_inserted_at',
        'ehealth_inserted_by',
        'ehealth_updated_at',
        'ehealth_updated_by',
        'legal_entity_type_id',
        'sync_status',
    ];

    protected $hidden = [
        'client_secret'
    ];

    protected $casts = [
        'accreditation' => LegalEntityAccreditationCast::class,
        'archive' => LegalEntityArchiveCast::class,
        'edr' => 'array',
        'inserted_at' => 'datetime',
        'updated_at' => 'datetime',
        'inserted_by' => 'string',
        'updated_by' => 'string',
        'contract_sync_status' => JobStatus::class,
        'contract_request_sync_status' => JobStatus::class,
    ];

    protected $attributes = [
        'is_active' => false,
    ];

    protected $appends = [
        'name',
    ];

    /**
     * Caches resolved route bindings for the lifetime of the current request.
     *
     * @var array<string, Model|null>
     */
    protected array $routeBindingCache = [];

    public null|object $owner;

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public function employeeRequests(): HasMany
    {
        return $this->hasMany(EmployeeRequest::class);
    }

    public function setAddressesAttribute($value)
    {
        $this->attributes['addresses'] = json_encode($value);
    }

    public function setKvedsAttribute($value)
    {
        $this->attributes['kveds'] = json_encode($value);
    }

    public function getNameAttribute(): ?string
    {
        return $this->edr['name'] ?? $this->beneficiary ?? null;
    }

    public function divisions(): HasMany
    {
        return $this->hasMany(Division::class);
    }

    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(\App\Models\Contracts\Contract::class, 'legal_entity_id');
    }

    public function contractRequests(): HasMany
    {
        return $this->hasMany(ContractRequest::class, 'contractor_legal_entity_id', 'uuid');
    }

    public function licenses(): HasMany
    {
        return $this->hasMany(License::class);
    }

    public function carePlans(): HasMany
    {
        return $this->hasMany(CarePlan::class);
    }

    public function equipments(): HasMany
    {
        return $this->hasMany(Equipment::class);
    }

    public function legators(): HasMany
    {
        return $this->hasMany(Legator::class);
    }

    public function reorganizedEmployeeDeclarations(): HasMany
    {
        return $this->hasMany(ReorganizationEmployeeDeclaration::class, 'legal_entity_id');
    }

    /**
     * Get the parent (successor) legal entity this entity was reorganized into.
     * Traverses legators.uuid → legators.legal_entity_id → legal_entities.id.
     *
     * @return HasOneThrough<LegalEntity, Legator>
     */
    public function parentLegalEntity(): HasOneThrough
    {
        return $this->hasOneThrough(
            LegalEntity::class, // final model
            Legator::class,     // intermediate model
            'uuid',             // legators.uuid = this.uuid
            'id',               // legal_entities.id = legators.legal_entity_id
            'uuid',             // local key on this model
            'legal_entity_id',  // key on legators pointing to parent legal entity
        );
    }

    /**
     * Relation to the reference LegalEntityTypes entry.
     *
     * @return BelongsTo
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(LegalEntityType::class, 'legal_entity_type_id');
    }

    /**
     * Get Owner Legal Entity
     *
     * @return object|null
     */
    public function getOwner(): ?object
    {
        return $this->employees()
            ->whereEmployeeType(Role::OWNER)
            ->whereStatus(Status::APPROVED)
            ->first();
    }

    public function healthcareServices(): HasMany
    {
        return $this->hasMany(HealthcareService::class);
    }

    public function addresses(): MorphMany
    {
        return $this->morphMany(Address::class, 'addressable');
    }

    public function phones(): MorphMany
    {
        return $this->morphMany(Phone::class, 'phoneable');
    }

    public function revisions(): MorphMany
    {
        return $this->morphMany(Revision::class, 'revisionable');
    }

    /**
     * Scope a query to the legal entities that are active both by status and by the activity flag.
     *
     * @param  Builder  $query
     * @return Builder
     */
    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->whereStatus(Status::ACTIVE)->whereIsActive(true);
    }

    /**
     * Determine whether the legal entity has been reorganized.
     */
    public function isReorganized(): bool
    {
        return $this->status === Status::REORGANIZED->value;
    }

    /**
     * Pharmacy legal entities dispense e-prescriptions; they do not issue referrals.
     */
    public function isPharmacy(): bool
    {
        return $this->type?->name === self::TYPE_PHARMACY;
    }

    /**
     * A null role means this entity cannot issue the requested conclusion (TV 3.8.1.1 and 3.8.2.1).
     */
    public function compositionAuthorRole(CompositionType $type): ?Role
    {
        return match ($this->type?->name) {
            self::TYPE_OUTPATIENT => Role::SPECIALIST,
            self::TYPE_PRIMARY_CARE => $type === CompositionType::TEMP_DISABILITY ? Role::DOCTOR : null,
            default => null,
        };
    }

    /**
     * Determine whether the legal entity has an active, non-expired primary license.
     */
    public function hasActivePrimaryLicense(): bool
    {
        return $this->licenses()
            ->whereIsPrimary(true)
            ->whereIsActive(true)
            ->where(static function (Builder $query): void {
                $query->whereNull('expiry_date')
                    ->orWhere('expiry_date', '>=', now()->toDateString());
            })
            ->exists();
    }

    /**
     * License type codes allowed as additional licenses for this legal entity type.
     * Driven by the LEGAL_ENTITY_<LEGAL_ENTITY_TYPE>_ADDITIONAL_LICENSE_TYPES configuration parameter.
     *
     * @return array
     */
    public function additionalLicenseTypeCodes(): array
    {
        return config('ehealth.legal_entity_' . strtolower($this->type->name) . '_additional_license_types', []);
    }

    /**
     * Scope a query to get all Legal Entities with selected fields
     * Default fields are: id, uuid, edr, legal_entity_type_id
     *
     * @param  Builder  $query
     * @param  array  $fields
     * @return void
     */
    #[Scope]
    protected function listByFields(Builder $query, array $fields = []): void
    {
        if (empty($fields)) {
            $query->select(['id', 'uuid', 'status', 'edr', 'legal_entity_type_id'])->orderBy('id');
        } else {
            $query->select($fields)->orderBy('id');
        }
    }

    /**
     * Updates the status of a legal entity's (whole or partial) sync process.
     *
     * @param  JobStatus  $status  The new status to set for the legal entity's sync entity
     * @param  string  $entityType  Optional entity type specification, defaults to empty string
     * @return void
     */
    public function setEntityStatus(JobStatus $status, string $entityType = ''): void
    {
        $column = $entityType . 'sync_status';

        // hasAttribute() is false when the column was never loaded on this instance (e.g. fresh create).
        if (!Schema::hasColumn($this->getTable(), $column)) {
            return;
        }

        $this->setAttribute($column, $status->value);
        $this->save();
        $this->refresh();
    }

    /**
     * Get the status of a legal entity's sync process based on entity type.
     *
     * @param  string|null  $entityType  The type of legal entity's entity sync process to check
     * @return JobStatus|string|null The status of the sync process of entity or null if not found
     */
    public function getEntityStatus(?string $entityType = ''): JobStatus|string|null
    {
        return $this->{$entityType . 'sync_status'};
    }

    /**
     * Determine whether a partial synchronization is blocked.
     * The overall synchronization and dependencies must be completed before a partial sync can start or resume.
     *
     * @param  string  $entityType  The entity whose own synchronization status is checked. When it is paused or failed
     *                              together with the overall synchronization, the overall one does not block it
     * @param  array<string>  $dependencies  Entity types whose synchronization must be completed
     * @return bool
     */
    public function isSyncBlocked(string $entityType = '', array $dependencies = []): bool
    {
        $isResumable = static fn (JobStatus|string|null $status): bool => \in_array($status, [
            JobStatus::PAUSED, JobStatus::PAUSED->value, JobStatus::FAILED, JobStatus::FAILED->value
        ], true);

        // The first login sync that stopped on this very entity pauses the overall status too, but it must be resumable
        $canResumeFirstLogin = $entityType !== ''
            && $isResumable($this->getEntityStatus())
            && $isResumable($this->getEntityStatus($entityType));

        foreach (['', ...$dependencies] as $dependency) {
            if ($dependency === '' && $canResumeFirstLogin) {
                continue;
            }

            $dependencyStatus = $this->getEntityStatus($dependency);

            if ($dependencyStatus !== JobStatus::COMPLETED && $dependencyStatus !== JobStatus::COMPLETED->value) {
                return true;
            }
        }

        if ($entityType === '') {
            return false;
        }

        $status = $this->getEntityStatus($entityType);
        $jobStatus = $status instanceof JobStatus ? $status : JobStatus::tryFrom($status ?? '');

        return $jobStatus?->blocksSync() ?? !empty($status);
    }

    /**
     * Memoize (or something like this) route-binding resolution per request to avoid duplicate queries
     * when Livewire's persistent middleware re-runs SubstituteBindings.
     */
    #[Override]
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        $key = $value.'|'.($field ?? $this->getRouteKeyName());

        if (!array_key_exists($key, $this->routeBindingCache)) {
            $this->routeBindingCache[$key] = parent::resolveRouteBinding($value, $field);
        }

        return $this->routeBindingCache[$key];
    }

    /**
     * Invalidate cached mapping for legal_entity_id -> legal_entity_type_id
     * immediately after the type changes, so permission scoping updates at once.
     */
    protected static function booted(): void
    {
        static::updated(function (LegalEntity $entity): void {
            if ($entity->wasChanged('legal_entity_type_id') || $entity->wasChanged('status')) {
                cache()->forget('le_type:' . $entity->getKey());
            }
        });
    }
}
