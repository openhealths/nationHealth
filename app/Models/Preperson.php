<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EHealthDateCast;
use App\Casts\UtcDateTimeCast;
use App\Enums\Person\Gender;
use App\Enums\Preperson\Status;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\DetectedIssue;
use App\Models\MedicalEvents\Sql\Device;
use App\Models\MedicalEvents\Sql\DeviceAssociation;
use App\Models\MedicalEvents\Sql\DeviceDispense;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Observation;
use App\Models\MedicalEvents\Sql\Specimen;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Preperson extends Model
{
    use HasCamelCasing;

    protected $table = 'prepersons';

    protected $fillable = [
        'uuid',
        'created_by',
        'external_id',
        'first_name',
        'last_name',
        'second_name',
        'gender',
        'birth_date',
        'emergency_contact',
        'death_date',
        'note',
        'reason_context',
        'status',
        'ehealth_inserted_at',
        'ehealth_inserted_by',
        'ehealth_updated_at',
        'ehealth_updated_by',
    ];

    protected $hidden = [
        'id',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'gender' => Gender::class,
        'emergency_contact' => 'array',
        'reason_context' => 'array',
        'status' => Status::class,
        'birth_date' => EHealthDateCast::class,
        'ehealth_inserted_at' => UtcDateTimeCast::class,
        'ehealth_updated_at' => UtcDateTimeCast::class,
    ];

    /**
     * Get the preperson's full name.
     *
     * @return Attribute
     */
    protected function fullName(): Attribute
    {
        return Attribute::make(
            get: fn(): string => trim("$this->lastName $this->firstName $this->secondName"),
        );
    }

    protected function isActive(): Attribute
    {
        return Attribute::get(fn(): bool => $this->status === Status::ACTIVE);
    }

    /**
     * Episodes registered for this preperson.
     *
     * @return HasMany
     */
    public function episodes(): HasMany
    {
        return $this->hasMany(Episode::class);
    }

    /**
     * Medical devices recorded for this preperson.
     *
     * @return HasMany
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * Specimens collected from this preperson.
     *
     * @return HasMany
     */
    public function specimens(): HasMany
    {
        return $this->hasMany(Specimen::class);
    }

    /**
     * Detected issues of the medical devices recorded for this preperson.
     *
     * @return HasMany
     */
    public function detectedIssues(): HasMany
    {
        return $this->hasMany(DetectedIssue::class);
    }

    /**
     * Observations recorded for this preperson.
     *
     * @return HasMany
     */
    public function observations(): HasMany
    {
        return $this->hasMany(Observation::class);
    }

    /**
     * Associations of the medical devices with this preperson.
     *
     * @return HasMany
     */
    public function deviceAssociations(): HasMany
    {
        return $this->hasMany(DeviceAssociation::class);
    }

    /**
     * Device dispenses recorded for this preperson.
     *
     * @return HasMany
     */
    public function deviceDispenses(): HasMany
    {
        return $this->hasMany(DeviceDispense::class);
    }

    /**
     * Merge requests raised to attach this preperson's records to an identified patient.
     *
     * @return HasMany
     */
    public function mergeRequests(): HasMany
    {
        return $this->hasMany(MergeRequest::class, 'merge_person_id')->latest('ehealth_inserted_at');
    }

    /**
     * Employee who created the preperson in this system.
     *
     * @return BelongsTo
     */
    public function createdByEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    /**
     * User who registered the preperson in eHealth, resolved from the inserted_by UUID.
     *
     * @return BelongsTo
     */
    public function insertedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ehealth_inserted_by', 'uuid');
    }

    /**
     * User who last updated the preperson in eHealth, resolved from the updated_by UUID.
     *
     * @return BelongsTo
     */
    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ehealth_updated_by', 'uuid');
    }

    #[Scope]
    protected function matchingNameOrUuid(Builder $query, string $term): Builder
    {
        if (Str::isUuid($term)) {
            return $query->whereUuid($term);
        }

        return $query->where(static fn(Builder $names) => $names
            ->whereLike('last_name', "%{$term}%")->orWhereLike('first_name', "%{$term}%"));
    }

    /**
     * Prepersons created by employees of the given legal entity.
     *
     * @param  Builder  $query
     * @param  int  $legalEntityId
     * @return Builder
     */
    #[Scope]
    protected function forLegalEntity(Builder $query, int $legalEntityId): Builder
    {
        return $query->whereHas(
            'createdByEmployee',
            static fn(Builder $employeeQuery): Builder => $employeeQuery->whereLegalEntityId($legalEntityId),
        );
    }

    /**
     * Build the eHealth external_id following the mask "A.B.C":
     * A — EDRPOU of the MIS, B — EDRPOU (RNOKPP) of the current legal entity (NMP),
     * C — this record's internal identifier (its primary key, assigned on registration).
     *
     * @return string
     */
    public function buildExternalId(): string
    {
        return sprintf(
            '%s.%s.%d',
            config('ehealth.api.mis_edrpou'),
            legalEntity()->edrpou,
            $this->id,
        );
    }
}
