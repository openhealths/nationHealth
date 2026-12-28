<?php

declare(strict_types=1);

namespace App\Models\MedicalEvents\Sql;

use App\Casts\UtcDateTimeCast;
use App\Contracts\SubmittedToEHealth;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionExtension;
use App\Enums\Composition\CompositionJobStatus;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Enums\JobStatus;
use App\Enums\Preperson\Status as PrepersonStatus;
use App\Models\MergeRequest;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository;
use Carbon\CarbonImmutable;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * @property int $draftRevision
 *
 * @property-read string|null $categoryLabel
 * @property-read Period|null $eventPeriod
 * @property-read bool $hasReadContext
 * @property-read bool $hasPendingSubmission
 * @property-read bool $isEditable
 * @property-read bool $isPrintable
 * @property-read bool $isReviewable
 * @property-read bool $isSignable
 * @property-read bool $isCancellable
 */
class Composition extends Model implements SubmittedToEHealth
{
    use HasCamelCasing;

    public const array DISABILITY_CASE_RELATIONS = [
        'typeConcept.coding', 'categoryConcept.coding', 'subject', 'author', 'encounter',
        'episodeOfCare', 'sectionFocus', 'relatedIdentifiers', 'events.period',
    ];

    private const array DETAIL_RELATIONS = [
        'typeConcept.coding',
        'categoryConcept.coding',
        'encounter.type.coding',
        'episodeOfCare.type.coding',
        'author.type.coding',
        'custodian.type.coding',
        'subject.type.coding',
        'sectionFocus.type.coding',
        'relatedIdentifiers.type.coding',
        'events.code.coding',
        'events.period',
    ];

    protected $fillable = [
        'uuid',

        'person_id',
        'preperson_id',
        'status',
        'title',
        'date',
        'type_id',
        'category_id',
        'encounter_id',
        'author_id',
        'custodian_id',
        'subject_id',
        'section_focus_id',
        'episode_of_care_id',
        'inform_with_uuid',
        'erln_disability_ticket',
        'is_accident',
        'is_intoxicated',
        'is_foreign_treatment',
        'is_force_renew',
        'treatment_violation',
        'treatment_violation_date',
        'newborn_birth_date',
        'newborn_sex',
        'ehealth_inserted_at',
        'synced_at',
    ];

    protected $hidden = [
        'id',
        'draft_revision',
        'person_id',
        'preperson_id',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => CompositionStatus::class,
            'draft_revision' => 'integer',
            'date' => UtcDateTimeCast::class,

            'is_accident' => 'boolean',
            'is_intoxicated' => 'boolean',
            'is_foreign_treatment' => 'boolean',
            'is_force_renew' => 'boolean',
            'treatment_violation_date' => 'immutable_date',
            'newborn_birth_date' => 'immutable_date',
            'ehealth_inserted_at' => UtcDateTimeCast::class,
            'synced_at' => UtcDateTimeCast::class,
        ];
    }

    protected function type(): Attribute
    {
        return Attribute::get(
            fn(): ?CompositionType => CompositionType::tryFrom((string) $this->typeConcept?->coding->first()?->code),
        );
    }

    protected function category(): Attribute
    {
        return Attribute::get(
            fn(): ?CompositionCategory => CompositionCategory::tryFrom((string) $this->categoryConcept?->coding->first()?->code),
        );
    }

    /**
     * Read the stored code directly so a category outside the supported clinical rules
     * remains visible without becoming an editable choice.
     */
    protected function categoryLabel(): Attribute
    {
        return Attribute::get(function (): ?string {
            $code = $this->categoryConcept?->coding->first()?->code;
            if (blank($code)) {
                return null;
            }

            $label = dictionary()->basics()->descriptionAt(CompositionCategory::DICTIONARY, $code, $this->dictionaryTimestamp());

            return filled($label) ? $label : $code;
        });
    }

    protected function encounterUuid(): Attribute
    {
        return Attribute::get(fn(): ?string => $this->encounter?->value);
    }

    protected function episodeOfCareUuid(): Attribute
    {
        return Attribute::get(fn(): ?string => $this->episodeOfCare?->value);
    }

    protected function authorUuid(): Attribute
    {
        return Attribute::get(fn(): ?string => $this->author?->value);
    }

    protected function subjectUuid(): Attribute
    {
        return Attribute::get(fn(): ?string => $this->subject?->value);
    }

    protected function sectionFocusUuid(): Attribute
    {
        return Attribute::get(fn(): ?string => $this->sectionFocus?->value);
    }

    protected function reviewFocusUuid(): Attribute
    {
        return Attribute::get(fn(): ?string => $this->sectionFocusUuid ?? $this->implicitReviewFocus($this->category));
    }

    protected function eventPeriod(): Attribute
    {
        return Attribute::get(fn(): ?Period => $this->events->firstWhere('position', 0)?->period)
            ->withoutObjectCaching();
    }

    protected function eventPeriodStartDate(): Attribute
    {
        return Attribute::get(fn() => $this->periodDate('start'));
    }

    protected function eventPeriodEndDate(): Attribute
    {
        return Attribute::get(fn() => $this->periodDate('end'));
    }

    protected function hasReadContext(): Attribute
    {
        return Attribute::get(
            fn(): bool => filled($this->uuid) && filled($this->subjectUuid)
                && filled($this->episodeOfCareUuid)
                && filled($this->encounterUuid),
        );
    }

    protected function hasPendingSubmission(): Attribute
    {
        return Attribute::get(fn(): bool => $this->pendingSubmissionsExists ?? $this->pendingSubmissions()->exists());
    }

    protected function isEditable(): Attribute
    {
        return Attribute::get(function (): bool {
            if ($this->status !== CompositionStatus::DRAFT || $this->uuid !== null) {
                return false;
            }

            // A missing receipt or suspended poll does not prove that eHealth rejected the request.
            return !($this->hasBlockingSubmission ?? $this->blockingSubmissions()->exists());
        });
    }

    protected function isReviewable(): Attribute
    {
        return Attribute::get(fn(): bool => $this->hasReadContext && !$this->hasPendingSubmission);
    }

    /**
     * Clinicians must be able to review the eHealth print form before signing. Printing is optional.
     * A PRELIMINARY conclusion already has a print form. A local DRAFT does not.
     *
     * НСЗУ technical requirements, edition 40 (order №629 of 20.11.2026):
     * МВН:  §3.8.1.6.2 (p. 89) requires getPrintForm before signing under §3.8.1.7.
     * МВТН: §3.8.2.8.3 (p. 95) requires the printable template before signing under §3.8.2.9.
     *
     * @see https://ehealth.gov.ua/wp-content/uploads/2026/11/40-MIS-Tehnichni-vymogy-v-redaktsii-nakazu-NSZU-629-vid-20.11.2026.pdf
     * @see https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/17571545201 Get Print Form — allowed statuses
     */
    protected function isPrintable(): Attribute
    {
        return Attribute::get(fn(): bool => $this->status !== CompositionStatus::DRAFT && $this->isReviewable);
    }

    protected function isSignable(): Attribute
    {
        return Attribute::get(fn(): bool => $this->status->isSignable() && $this->isReviewable);
    }

    protected function isCancellable(): Attribute
    {
        return Attribute::get(fn(): bool => $this->status->isCancellable() && $this->isReviewable);
    }

    protected function erln(): Attribute
    {
        return Attribute::get(fn() => $this->integrations->where('component', 'ERLN')->firstWhere('type', 'CREATE_ERLN_RECORD'))
            ->withoutObjectCaching();
    }

    protected function compositionDateFormatted(): Attribute
    {
        return Attribute::get(fn(): ?string => $this->date?->format(config('app.date_format')));
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function preperson(): BelongsTo
    {
        return $this->belongsTo(Preperson::class);
    }

    public function typeConcept(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'type_id');
    }

    public function categoryConcept(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'category_id');
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'encounter_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'author_id');
    }

    public function custodian(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'custodian_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'subject_id');
    }

    public function sectionFocus(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'section_focus_id');
    }

    public function episodeOfCare(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'episode_of_care_id');
    }

    public function relatedIdentifiers(): BelongsToMany
    {
        return $this->belongsToMany(Identifier::class, 'composition_relations', 'composition_id', 'identifier_id')
            ->withPivot(['code', 'position'])->orderByPivot('position');
    }

    public function integrations(): HasMany
    {
        return $this->hasMany(CompositionIntegration::class);
    }

    public function ehealthLinks(): MorphMany
    {
        return $this->morphMany(CompositionLink::class, 'linkable');
    }

    public function latestSubmission(): MorphOne
    {
        return $this->morphOne(CompositionLink::class, 'linkable')->latestOfMany();
    }

    public function pendingSubmissions(): MorphMany
    {
        return $this->ehealthLinks()->pending();
    }

    public function blockingSubmissions(): MorphMany
    {
        return $this->ehealthLinks()->whereDoesntHave('job', fn(Builder $job) => $job->whereStatus(JobStatus::FAILED->value)
            ->where('response_data->status', CompositionJobStatus::FAILED->value)->whereNull('response_data->compositionUuid'));
    }

    public function events(): HasMany
    {
        return $this->hasMany(CompositionEvent::class)->orderBy('position');
    }

    #[Scope]
    protected function withAllRelations(Builder $query): Builder
    {
        return $query->with([
            ...self::DETAIL_RELATIONS,
            'integrations',
            'latestSubmission.job',
        ]);
    }

    #[Scope]
    protected function withDisabilityCaseRelations(Builder $query): Builder
    {
        return $query->with(self::DISABILITY_CASE_RELATIONS);
    }

    #[Scope]
    protected function forPatient(Builder $query, Person|Preperson $patient): Builder
    {
        return $patient instanceof Preperson
            ? $query->where('preperson_id', $patient->id)
            : $query->where('person_id', $patient->id);
    }

    /**
     * Only a signed identification links an earlier preperson card to this patient.
     */
    #[Scope]
    protected function forPatientWithSignedMerges(Builder $query, Person|Preperson $patient): Builder
    {
        if ($patient instanceof Preperson) {
            return $query->forPatient($patient);
        }

        return $query->where(fn(Builder $cards) => $cards->forPatient($patient)
            ->orWhereIn('preperson_id', MergeRequest::signedFor($patient)->select('merge_person_id')));
    }

    #[Scope]
    protected function forSubject(Builder $query, string $uuid): Builder
    {
        return $query->whereRelation('subject', 'value', $uuid);
    }

    #[Scope]
    protected function forEncounter(Builder $query, string $uuid): Builder
    {
        return $query->whereRelation('encounter', 'value', $uuid);
    }

    #[Scope]
    protected function forEpisode(Builder $query, string $uuid): Builder
    {
        return $query->whereRelation('episodeOfCare', 'value', $uuid);
    }

    #[Scope]
    protected function forFocus(Builder $query, string $uuid): Builder
    {
        return $query->whereRelation('sectionFocus', 'value', $uuid);
    }

    #[Scope]
    protected function forType(Builder $query, string $typeCode): Builder
    {
        return $query->whereRelation('typeConcept.coding', 'code', $typeCode);
    }

    #[Scope]
    protected function forCategory(Builder $query, string $categoryCode): Builder
    {
        return $query->whereRelation('categoryConcept.coding', 'code', $categoryCode);
    }

    #[Scope]
    protected function referencing(Builder $query, string $uuid): Builder
    {
        return $query->whereRelation('relatedIdentifiers', 'value', $uuid);
    }

    /**
     * Local drafts and conclusions entered in error do not block birth registration.
     */
    #[Scope]
    protected function activeBirthConclusions(Builder $query): Builder
    {
        return $query->forType(CompositionType::NEWBORN->value)
            ->whereNotIn('status', [CompositionStatus::DRAFT, CompositionStatus::ENTERED_IN_ERROR]);
    }

    #[Scope]
    protected function visibleOnCard(Builder $query, Person|Preperson $card, User $user): void
    {
        $query->where(function (Builder $cards) use ($card, $user): void {
            $cards->forPatient($card);
            if ($card instanceof Person && $card->uuid && $user->can('viewAny', Preperson::class)) {
                // A birth draft belongs to the newborn even when opened from the mother's card.
                $cards->orWhere(fn(Builder $birth) => $birth->whereStatus(CompositionStatus::DRAFT->value)
                    ->whereRelation('preperson', 'status', '!=', PrepersonStatus::DRAFT->value)
                    ->forFocus($card->uuid)
                    ->forType(CompositionType::NEWBORN->value));
            }
        })->visibleTo($user);
    }

    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $query->where(function (Builder $visible) use ($user): void {
            $visible->where('status', '!=', CompositionStatus::DRAFT->value);
            if ($user->cannot('composition:create') && $user->cannot('composition:read')) {
                return;
            }

            foreach (CompositionType::cases() as $type) {
                // A user can hold several positions. The record and its job must name the same employee.
                foreach ($user->conclusionAuthorUuids($type) as $author) {
                    $visible->orWhere(fn(Builder $draft) => $draft->ownedDraft($user, $type, $author));
                }
            }
        });
    }

    #[Scope]
    protected function ownedDraft(Builder $query, User $user, CompositionType $type, string $author): void
    {
        $query->whereStatus(CompositionStatus::DRAFT->value)->whereNull('uuid')
            ->where(function (Builder $record) use ($author, $type): void {
                $record->whereRelation('custodian', 'value', legalEntity()->uuid)
                    ->forType($type->value)
                    ->whereRelation('author', 'value', $author)
                    // Migrated drafts may have only a patient and a job. Check the author on that job below.
                    ->orWhere(fn(Builder $legacy) => $legacy->whereNull('author_id')->whereNull('custodian_id')->whereNull('type_id')->has('ehealthLinks'));
            })->where(function (Builder $submission) use ($user, $type, $author): void {
                $submission->whereDoesntHave('ehealthLinks')->orWhereHas('latestSubmission.job', fn(Builder $job) => $job
                    ->where('request_data->context->type', $type->value)->where('request_data->context->author', $author)
                    ->where(fn(Builder $owner) => $owner->where('request_data->userId', $user->id)
                        ->where('request_data->legalEntityId', legalEntity()->id)
                        ->orWhere(fn(Builder $legacy) => $legacy->whereJsonDoesntContainKey('request_data->userId')
                            ->whereJsonDoesntContainKey('request_data->legalEntityId'))));
            });
    }

    /**
     * Only a self-care disability conclusion may omit the focus.
     */
    public function implicitReviewFocus(?CompositionCategory $category): ?string
    {
        return $this->type === CompositionType::TEMP_DISABILITY && !$category?->requiresCaregiver() ? $this->subjectUuid : null;
    }

    public function withinCancellationWindow(): bool
    {
        $days = config('composition.cancel_days.' . $this->type->value);

        // A clock change in Kyiv must not shorten or extend the cancellation window.
        return $this->date && is_int($days) && !$this->date->utc()->addDays($days)->isPast();
    }

    public function supportsErln(): bool
    {
        return $this->type === CompositionType::TEMP_DISABILITY && $this->sectionFocusUuid
            && $this->sectionFocus->type->first()?->coding->first()?->code === 'person'
            && (!$this->prepersonId || $this->subjectUuid !== $this->sectionFocusUuid);
    }

    public function hasRetryableErlnError(): bool
    {
        $erln = $this->erln;

        return $erln?->integrationStatus === 'ERROR' && filled($erln->statusMessage)
            && !in_array($erln->taskStatus, ['PENDING', 'IN_PROGRESS'], true);
    }

    public function belongsToCard(Person|Preperson $card): bool
    {
        if ($card instanceof Person && $this->type === CompositionType::NEWBORN) {
            return $this->sectionFocusUuid === $card->uuid && $this->preperson && $this->preperson->uuid === $this->subjectUuid;
        }

        $owner = $card instanceof Person ? $this->personId : $this->prepersonId;

        return $card->id === $owner && $card->uuid === $this->subjectUuid;
    }

    /** @return array{patientId: string, compositionId: string, episodeId: string, encounterId: string} */
    public function readContext(): array
    {
        return [
            'patientId' => $this->subjectUuid,
            'compositionId' => $this->uuid,
            'episodeId' => $this->episodeOfCareUuid,
            'encounterId' => $this->encounterUuid,
        ];
    }

    public function relationLabel(string $code): string
    {
        $label = dictionary()->basics()->descriptionAt('COMPOSITION_RELATION_CODE', $code, $this->dictionaryTimestamp());

        return filled($label) ? $label : $code;
    }

    /** Local presentation only. Signing always uses a fresh eHealth response. */
    public function toDetail(): array
    {
        $this->loadMissing(self::DETAIL_RELATIONS);
        $extensions = [];
        foreach (CompositionExtension::cases() as $field) {
            $value = $this->getAttribute($field->column());
            if ($value === null) {
                continue;
            }
            $extensions[] = [
                'valueCode' => $field->value,
                $field->valueKey() => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value,
            ];
        }
        $identifiers = Repository::identifier();
        $concepts = Repository::codeableConcept();
        $periods = Repository::period();
        $identifier = static fn(?Identifier $value): ?array => $value === null ? null : $identifiers->toReference($value)['identifier'];
        $detail = [
            'identifier' => ['value' => $this->uuid],
            'status' => $this->status->value,
            'title' => $this->title,
            'date' => $this->isoDate($this->getRawOriginal('date')),
            'type' => $this->typeConcept === null ? null : $concepts->toResource($this->typeConcept),
            'category' => $this->categoryConcept === null ? null : $concepts->toResource($this->categoryConcept),
            'section' => ['focus' => $identifier($this->sectionFocus)],
            'event' => [],
            'extension' => $extensions,
        ];
        foreach ($this->events as $event) {
            $result = [];
            if ($event->code !== null) {
                $result['code'] = $concepts->toResource($event->code);
            }
            if ($event->period !== null) {
                $result['period'] = $periods->toResource($event->period);
            }
            $detail['event'][] = $result;
        }
        foreach (['encounter', 'episodeOfCare', 'author', 'custodian', 'subject'] as $reference) {
            $detail[$reference] = $identifier($this->{$reference});
        }
        foreach ($this->relatedIdentifiers as $target) {
            $detail['relatesTo'][] = ['code' => $target->pivot->code, 'targetIdentifier' => $identifier($target)];
        }

        return $detail;
    }

    /**
     * Some imports have only the document date. Undated drafts use current wording.
     */
    public function dictionaryTimestamp(): ?CarbonImmutable
    {
        return ($this->ehealthInsertedAt ?? $this->date)?->utc();
    }

    private function periodDate(string $boundary): string
    {
        $date = $this->eventPeriod?->getRawOriginal($boundary);

        return $date ? CarbonImmutable::parse($date, 'UTC')->utc()->format(config('app.date_format')) : '';
    }

    private function isoDate(?string $value): ?string
    {
        return $value ? rtrim(rtrim(CarbonImmutable::parse($value, 'UTC')->utc()->format('Y-m-d\TH:i:s.u'), '0'), '.') . 'Z' : null;
    }
}
