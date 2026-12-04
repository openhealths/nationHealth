<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\UtcDateTimeCast;
use App\Enums\HealthcareService\Status;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use Database\Factories\HealthcareServiceFactory;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthcareService extends Model
{
    use HasCamelCasing;
    /** @use HasFactory<HealthcareServiceFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'speciality_type',
        'providing_condition',
        'license_id',
        'division_id',
        'category_id',
        'type_id',
        'comment',
        'coverage_area',
        'available_time',
        'not_available',
        'status',
        'ehealth_inserted_at',
        'ehealth_inserted_by',
        'is_active',
        'legal_entity_id',
        'licensed_healthcare_service',
        'ehealth_updated_at',
        'ehealth_updated_by',
    ];

    protected $casts = [
        'available_time' => 'json',
        'not_available' => 'json',
        'coverage_area' => 'json',
        'licensed_healthcare_service' => 'json',
        'status' => Status::class,
        'ehealth_inserted_at' => UtcDateTimeCast::class,
        'ehealth_updated_at' => UtcDateTimeCast::class,
        'created_at' => 'datetime',
    ];

    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'category_id');
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'type_id');
    }

    /**
     * Code of the service category.
     *
     * @return Attribute
     */
    protected function categoryCode(): Attribute
    {
        return Attribute::make(get: fn(): ?string => $this->category?->coding->first()?->code);
    }

    /**
     * Code of the service type, null when the service has none.
     *
     * @return Attribute
     */
    protected function typeCode(): Attribute
    {
        return Attribute::make(get: fn(): ?string => $this->type?->coding->first()?->code);
    }

    /**
     * Status of the license the service is provided under, null when the service has none.
     *
     * @return Attribute
     */
    protected function licenseStatus(): Attribute
    {
        return Attribute::make(get: fn(): ?string => $this->licensedHealthcareService['status'] ?? null);
    }

    /**
     * List of healthcare services for the current legal entity.
     *
     * @param  Builder  $query
     * @param  int  $legalEntityId
     * @return Builder
     */
    #[Scope]
    protected function filterByLegalEntity(Builder $query, int $legalEntityId): Builder
    {
        return $query->where('legal_entity_id', $legalEntityId)
            ->select([
                'id',
                'uuid',
                'legal_entity_id',
                'division_id',
                'category_id',
                'type_id',
                'speciality_type',
                'providing_condition',
                'licensed_healthcare_service',
                'ehealth_inserted_at',
                'status',
                'created_at',
            ])
            ->with(['division:id,name,status', 'category.coding', 'type.coding'])
            ->orderByRaw('COALESCE(ehealth_inserted_at, created_at) DESC')
            ->orderByDesc('created_at');
    }

    /**
     * Healthcare services of the category with the given code.
     *
     * @param  Builder  $query
     * @param  string  $categoryCode
     * @return Builder
     */
    #[Scope]
    protected function forCategory(Builder $query, string $categoryCode): Builder
    {
        return $query->whereHas('category.coding', static fn(Builder $coding): Builder => $coding->where('code', $categoryCode));
    }

    /**
     * Healthcare services of the type with the given code.
     *
     * @param  Builder  $query
     * @param  string  $typeCode
     * @return Builder
     */
    #[Scope]
    protected function forType(Builder $query, string $typeCode): Builder
    {
        return $query->whereHas('type.coding', static fn(Builder $coding): Builder => $coding->where('code', $typeCode));
    }

    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->whereLegalEntityId(legalEntity()->id)
            ->whereIsActive(true)
            ->whereStatus(Status::ACTIVE)
            ->with('division:id,name')
            ->select(['division_id', 'uuid', 'speciality_type'])
            ->orderBy('speciality_type');
    }
}
