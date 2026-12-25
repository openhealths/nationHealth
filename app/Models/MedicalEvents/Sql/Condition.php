<?php

declare(strict_types=1);

namespace App\Models\MedicalEvents\Sql;

use App\Casts\EHealthTimestampCast;
use App\Enums\Person\ConditionClinicalStatus;
use App\Enums\Person\ConditionVerificationStatus;
use App\Enums\Person\EncounterStatus;
use App\Models\Icd10;
use App\Models\Person\Person;
use App\Models\Preperson;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Condition extends Model
{
    use HasCamelCasing;

    protected $fillable = [
        'uuid',
        'person_id',
        'preperson_id',
        'primary_source',
        'asserter_id',
        'report_origin_id',
        'context_id',
        'code_id',
        'clinical_status',
        'verification_status',
        'severity_id',
        'onset_date',
        'asserted_date',
        'explanatory_letter',
        'ehealth_inserted_at',
        'ehealth_updated_at',
        'stage_summary_id',
    ];

    protected $casts = [
        'clinical_status' => ConditionClinicalStatus::class,
        'verification_status' => ConditionVerificationStatus::class,
        'onset_date' => EHealthTimestampCast::class,
        'asserted_date' => EHealthTimestampCast::class,
        'ehealth_inserted_at' => EHealthTimestampCast::class,
        'ehealth_updated_at' => EHealthTimestampCast::class,
    ];

    protected $hidden = [
        'id',
        'person_id',
        'preperson_id',
        'asserter_id',
        'report_origin_id',
        'context_id',
        'code_id',
        'severity_id',
        'stage_summary_id',
        'created_at',
        'updated_at',
    ];

    protected $appends = [
        'evidences',
        'stage',
    ];

    public function preperson(): BelongsTo
    {
        return $this->belongsTo(Preperson::class);
    }

    public function asserter(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'asserter_id');
    }

    public function reportOrigin(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'report_origin_id');
    }

    public function context(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'context_id');
    }

    public function code(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'code_id');
    }

    public function severity(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'severity_id');
    }

    public function bodySites(): BelongsToMany
    {
        return $this->belongsToMany(CodeableConcept::class, 'condition_body_sites')->withTimestamps();
    }

    public function stageSummary(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'stage_summary_id');
    }

    public function evidencesRelation(): HasMany
    {
        return $this->hasMany(ConditionEvidence::class, 'condition_id');
    }

    public function stage(): Attribute
    {
        return Attribute::make(
            get: fn() => $this->stageSummary ? [
                'summary' => $this->stageSummary->toArray(),
            ] : null,
        );
    }

    public function evidences(): Attribute
    {
        return Attribute::make(
            get: function (): array {
                $evidences = $this->evidencesRelation;

                return [
                    [
                        'codes' => $evidences
                            ->filter(static fn(ConditionEvidence $evidence): bool => $evidence->codes !== null)
                            ->values()
                            ->map(static fn(ConditionEvidence $evidence): array => $evidence->codes->toArray())
                            ->toArray(),
                        'details' => $evidences
                            ->filter(static fn(ConditionEvidence $evidence): bool => $evidence->details !== null)
                            ->values()
                            ->map(static fn(ConditionEvidence $evidence): array => $evidence->details->toArray())
                            ->toArray(),
                    ],
                ];
            },
        );
    }

    /**
     * Description of the condition's code, worded as it was when the condition was created, a code withdrawn since
     * included, so that every page shows the same wording. ICD-10-AM codes are kept in their own table.
     *
     * @return Attribute
     */
    public function codeDisplay(): Attribute
    {
        return Attribute::make(
            get: function (): ?string {
                $coding = $this->code?->coding?->first();

                if ($coding === null) {
                    return null;
                }

                if ($coding->system === 'eHealth/ICD10_AM/condition_codes') {
                    return Icd10::where('code', $coding->code)->value('description') ?? $coding->code;
                }

                $description = $coding->system === null ? null : dictionary()->basics()->descriptionAt(
                    $coding->system,
                    $coding->code,
                    $this->ehealthInsertedAt,
                );

                return $description ?? $coding->code;
            },
        );
    }

    public function getCodeStringAttribute(): ?string
    {
        return $this->code?->coding?->first()?->code;
    }

    /**
     * Filter conditions belonging to the given patient (person or preperson).
     *
     * @param  Builder  $query
     * @param  Person|Preperson  $patient
     * @return Builder
     */
    #[Scope]
    protected function forPatient(Builder $query, Person|Preperson $patient): Builder
    {
        return $patient instanceof Preperson
            ? $query->wherePrepersonId($patient->id)
            : $query->wherePersonId($patient->id);
    }

    /**
     * Filter conditions fetched from eHealth. A condition stored from the data sent from here lacks the insertion date.
     *
     * @param  Builder  $query
     * @return Builder
     */
    #[Scope]
    protected function fetchedFromEHealth(Builder $query): Builder
    {
        return $query->whereNotNull('ehealth_inserted_at');
    }

    /**
     * Filter the patient's conditions of the current legal entity. Of the managing organizations the rule names,
     * only the episode's one is stored for a condition, through the encounter it was created within.
     *
     * ABAC rule 2.
     *
     * @param  Builder  $query
     * @param  Person|Preperson  $patient
     * @return Builder
     */
    #[Scope]
    protected function forLegalEntity(Builder $query, Person|Preperson $patient): Builder
    {
        return $query->forPatient($patient)->whereHas(
            'context',
            static fn(Builder $identifier): Builder => $identifier->whereIn(
                'value',
                Encounter::forLegalEntity($patient)->pluck('uuid'),
            ),
        );
    }

    /**
     * Filter the patient's conditions created within an encounter whose episode is managed by the current legal entity.
     *
     * ABAC rule 3.
     *
     * @param  Builder  $query
     * @param  Person|Preperson  $patient
     * @return Builder
     */
    #[Scope]
    protected function inEpisodeOfLegalEntity(Builder $query, Person|Preperson $patient): Builder
    {
        return $query->forPatient($patient)->whereHas(
            'context',
            static fn(Builder $identifier): Builder => $identifier->whereIn(
                'value',
                Encounter::inEpisodeOfLegalEntity($patient)->pluck('uuid'),
            ),
        );
    }

    /**
     * Filter the patient's conditions created within an encounter originated by an episode managed by the current
     * legal entity.
     *
     * ABAC rule 8.
     *
     * @param  Builder  $query
     * @param  Person|Preperson  $patient
     * @return Builder
     */
    #[Scope]
    protected function inEncounterOriginatedInLegalEntity(Builder $query, Person|Preperson $patient): Builder
    {
        return $query->forPatient($patient)->whereHas(
            'context',
            static fn(Builder $identifier): Builder => $identifier->whereIn(
                'value',
                Encounter::originatedInLegalEntity($patient)->pluck('uuid'),
            ),
        );
    }

    /**
     * Conditions of the patient the user may read: with access to all the patient's data (an active declaration or
     * approval) all of them, including the ones of the persons and prepersons merged into a person, otherwise only the patient's
     * own ones of the current legal entity or created within an encounter originated by its episode.
     *
     * @param  Builder  $query
     * @param  Person|Preperson  $patient
     * @param  bool  $hasPatientAccess
     * @return Builder
     */
    #[Scope]
    protected function readableFor(Builder $query, Person|Preperson $patient, bool $hasPatientAccess): Builder
    {
        if ($hasPatientAccess) {
            return $patient instanceof Person
                ? $patient->filterRecordsWithMerged($query)
                : $query->forPatient($patient);
        }

        return $query->where(
            static fn(Builder $condition): Builder => $condition->forLegalEntity($patient)
                ->orWhere(
                    static fn(Builder $originated): Builder => $originated->inEncounterOriginatedInLegalEntity($patient),
                ),
        );
    }

    /**
     * Leave out the records of an encounter package eHealth has not accepted yet, which is still a draft, including the
     * draft encounters of the persons and prepersons merged into a person.
     *
     * @param  Builder  $query
     * @param  Person|Preperson  $patient
     * @return Builder
     */
    #[Scope]
    protected function notInDraftEncounter(Builder $query, Person|Preperson $patient): Builder
    {
        return $query->whereDoesntHave(
            'context',
            static fn(Builder $identifier): Builder => $identifier->whereIn(
                'value',
                Encounter::readableFor($patient, true)->whereStatus(EncounterStatus::DRAFT)->pluck('uuid'),
            ),
        );
    }

    /**
     * Filter conditions created within the given encounter, which is stored as the context identifier.
     *
     * @param  Builder  $query
     * @param  string  $encounterId
     * @return Builder
     */
    #[Scope]
    protected function forEncounter(Builder $query, string $encounterId): Builder
    {
        return $query->whereHas(
            'context',
            static fn(Builder $identifier): Builder => $identifier->whereValue($encounterId),
        );
    }

    /**
     * Filter the conditions the diagnoses of the encounter refer to, with the code shown for each of them.
     * A diagnosis references its condition by an identifier, whose value is the UUID of the condition.
     * The value is a string, while the UUID of the condition is not, so the UUID is compared as text.
     *
     * @param  Builder  $query
     * @param  int  $encounterId
     * @return Builder
     */
    #[Scope]
    protected function diagnosedInEncounter(Builder $query, int $encounterId): Builder
    {
        $identifierIds = EncounterDiagnose::query()
            ->select('condition_id')
            ->where('encounter_id', $encounterId);

        $conditionUuids = Identifier::query()
            ->select('value')
            ->whereIn('id', $identifierIds);

        return $query->whereIn(DB::raw($query->qualifyColumn('uuid') . '::text'), $conditionUuids)->with('code.coding');
    }

    /**
     * Order by most recently updated in eHealth first, keeping records without a timestamp last.
     *
     * @param  Builder  $query
     * @return Builder
     */
    #[Scope]
    protected function recentlyUpdatedFirst(Builder $query): Builder
    {
        return $query->orderByRaw('CASE WHEN ehealth_updated_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('ehealth_updated_at');
    }

    /**
     * Limit conditions to the codes allowed in the patient summary.
     *
     * @param  Builder  $query
     * @return Builder
     */
    #[Scope]
    protected function allowedForSummary(Builder $query): Builder
    {
        return $query->whereHas(
            'code.coding',
            static fn(Builder $coding): Builder => $coding->whereIn(
                'code',
                config('ehealth.condition.summary_conditions_allowed'),
            ),
        );
    }

    /**
     * Scope to eager load all condition relationships.
     */
    #[Scope]
    protected function withAllRelations(Builder $query): Builder
    {
        return $query->with([
            'asserter.type.coding',
            'reportOrigin.coding',
            'context.type.coding',
            'code.coding',
            'severity.coding',
            'bodySites.coding',
            'stageSummary.coding',
            'evidencesRelation.codes.coding',
            'evidencesRelation.details.type.coding',
        ]);
    }
}
