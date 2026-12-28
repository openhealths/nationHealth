<?php

declare(strict_types=1);

namespace App\Livewire\Composition\Forms;

use App\Dto\Composition\TempDisability\Form as FormData;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionType;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Models\MedicalEvents\Sql\Composition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

class CompositionTempDisabilityForm extends BaseCompositionForm
{
    private const string VIOLATION_DICTIONARY = 'COMPOSITION_TREATMENT_VIOLATION';

    public string $eventPeriodStart = '';

    public string $eventPeriodEnd = '';

    public bool $isAccident = false;

    public bool $isIntoxicated = false;

    public bool $isForeignTreatment = false;

    public bool $isForceRenew = false;

    public ?string $treatmentViolation = null;

    public ?string $treatmentViolationDate = null;

    #[Locked]
    public bool $acknowledgedUnidentifiedErln = false;

    #[Locked]
    public ?string $relatesToTargetUuid = null;

    #[Locked]
    public ?string $relatesToCode = null;

    /**
     * @return array<string, string> Categories available for the current patient identity.
     */
    public function categoryOptions(): array
    {
        $active = dictionary()->basics()->byName(CompositionCategory::DICTIONARY)->asCodeDescription();

        return collect(CompositionCategory::forType(CompositionType::TEMP_DISABILITY))
            ->filter(fn(CompositionCategory $category) => $active->has($category->value)
                && (!$this->isUnidentified || $category->isAllowedForPreperson()))
            ->mapWithKeys(fn(CompositionCategory $category) => [$category->value => $active->get($category->value)])->all();
    }

    /**
     * Offer and accept only active codes when editing a conclusion.
     *
     * @return array<string, string>
     */
    public function violationOptions(): array
    {
        return dictionary()->basics()->byName(self::VIOLATION_DICTIONARY)->asCodeDescription()->all();
    }

    /**
     * Keep the wording used when eHealth recorded the conclusion, even for withdrawn codes.
     */
    public static function violationLabel(?Composition $record, ?string $formCode = null): string
    {
        $code = $record ? $record->treatmentViolation : $formCode;
        if (blank($code)) {
            return '-';
        }

        $label = dictionary()->basics()->descriptionAt(self::VIOLATION_DICTIONARY, $code, $record?->dictionaryTimestamp());

        return filled($label) ? $label : $code;
    }

    /**
     * Only sickness for an unidentified patient requires the ERLN warning.
     */
    public function needsErlnAcknowledgment(): bool
    {
        return $this->isUnidentified && $this->category === CompositionCategory::SICKNESS->value;
    }

    /**
     * Use the same restrictions for displaying, clearing and validating extensions.
     */
    public function allowsExtension(string $field): bool
    {
        return !($field === 'isForeignTreatment' && $this->isUnidentified)
            && in_array($this->category, config("composition.extensions.$field", []), true);
    }

    /**
     * For care categories the patient and the person unable to work must be different.
     */
    public function requiresCaregiver(): bool
    {
        return CompositionCategory::tryFrom($this->category)?->requiresCaregiver() ?? false;
    }

    /**
     * A continuation uses the previous period locally. Only a clarification sends a replacement link.
     */
    public function isContinuation(): bool
    {
        return $this->relatesToCode === 'appends';
    }

    /**
     * Discard values hidden by the new category and require a fresh ERLN acknowledgement.
     */
    public function resetCategoryDependentFields(): void
    {
        $this->acknowledgedUnidentifiedErln = false;
        foreach (array_keys(config('composition.extensions')) as $field) {
            if (!$this->allowsExtension($field)) {
                $this->$field = $field === 'treatmentViolation' ? null : false;
            }
        }
        if (!$this->treatmentViolation) {
            $this->treatmentViolationDate = null;
        }
        if ($this->category === CompositionCategory::PREGNANCY->value) {
            $this->eventPeriodEnd = '';
        }
    }

    /**
     * Validate both drafts and submissions. A continuation can report a violation from an earlier period.
     */
    public function rules(): array
    {
        $format = config('app.date_format');

        return [
            ...parent::rules(),
            'sectionFocusUuid' => [
                'required', 'uuid',
                $this->requiresCaregiver()
                    ? 'different:subjectUuid' : 'same:subjectUuid',
            ],
            'category' => ['required', Rule::in(array_keys($this->categoryOptions()))],
            'eventPeriodStart' => ['required', 'date_format:' . $format],
            'eventPeriodEnd' => ['required', 'date_format:' . $format, 'after_or_equal:eventPeriodStart'],
            'isAccident' => [$this->allowsExtension('isAccident') ? 'boolean' : 'declined'],
            'isIntoxicated' => [$this->allowsExtension('isIntoxicated') ? 'boolean' : 'declined'],
            'isForeignTreatment' => [$this->allowsExtension('isForeignTreatment') ? 'boolean' : 'declined'],
            'isForceRenew' => [$this->allowsExtension('isForceRenew') ? 'boolean' : 'declined'],
            'treatmentViolation' => ['nullable', 'string', Rule::prohibitedIf(!$this->allowsExtension('treatmentViolation')), Rule::in(array_keys($this->violationOptions()))],
            'treatmentViolationDate' => [
                'exclude_without:treatmentViolation', 'required', 'date_format:' . $format,
                Rule::when(!$this->isContinuation() || $this->isForceRenew, 'after_or_equal:eventPeriodStart'),
                'before_or_equal:eventPeriodEnd', 'before_or_equal:today',
            ],
            'relatesToTargetUuid' => ['nullable', 'required_with:relatesToCode', 'uuid'],
            'relatesToCode' => ['nullable', 'required_with:relatesToTargetUuid', Rule::in(['appends', 'replaces'])],
            'acknowledgedUnidentifiedErln' => $this->needsErlnAcknowledgment() ? ['accepted'] : ['boolean'],
        ];
    }

    /**
     * Leave the pregnancy end date for the clinician to choose from the permitted durations.
     */
    public function applyDefaultPeriodDates(): void
    {
        $this->eventPeriodStart = $this->eventPeriodStart ?: now()->format(config('app.date_format'));

        if (!$this->eventPeriodEnd && $this->category !== CompositionCategory::PREGNANCY->value) {
            $this->eventPeriodEnd = $this->eventPeriodStart;
        }
    }

    /**
     * Wait for a complete start date before displaying pregnancy options or a configuration error.
     */
    public function hasPregnancyStart(): bool
    {
        return $this->category === CompositionCategory::PREGNANCY->value
            && CarbonImmutable::canBeCreatedFromFormat($this->eventPeriodStart, config('app.date_format'));
    }

    /**
     * Count the first day in the configured duration (TV 3.8.2.5.4).
     *
     * @return array<int, string> End dates keyed by duration in days.
     */
    public function allowedPregnancyEndDates(): array
    {
        if (!$this->hasPregnancyStart()) {
            return [];
        }

        $setting = $this->isContinuation() ? 'appended' : 'new';
        $format = config('app.date_format');
        $start = $this->periodDate($this->eventPeriodStart);

        return collect(config("composition.pregnancy.$setting"))
            ->filter(fn($days) => filter_var($days, FILTER_VALIDATE_INT) && $days > 0)
            ->sort()->mapWithKeys(fn($days) => [$days => $start->addDays($days - 1)->format($format)])->all();
    }

    /**
     * Check issuance limits after form validation, only when submitting to eHealth.
     *
     * @throws CompositionGuardException
     */
    public function assertPeriodAllowed(): void
    {
        $start = $this->periodDate($this->eventPeriodStart);
        $end = $this->periodDate($this->eventPeriodEnd);
        $today = CarbonImmutable::today();
        $pregnancy = $this->category === CompositionCategory::PREGNANCY->value;
        if (!$pregnancy && $start->gt($today)) {
            throw new CompositionGuardException(__('compositions.errors.future_period'));
        }

        $delay = config("composition.start_days.$this->category", config('composition.start_days.default'));
        $limit = config("composition.single_days.$this->category", config('composition.single_days.default'));
        if ($this->relatesToCode !== 'replaces' && !$this->isForeignTreatment && !$this->isForceRenew
            && ($start->lt($today->subDays($delay)) || $end->gte($start->addDays($limit)))) {
            throw new CompositionGuardException(__('compositions.errors.period_restricted', compact('delay', 'limit')));
        }

        if (!$pregnancy) {
            return;
        }
        if ($start->gt($today) !== $this->isContinuation()) {
            throw new CompositionGuardException(__('compositions.errors.pregnancy_start'));
        }
        $dates = $this->allowedPregnancyEndDates();
        if (!$dates) {
            throw new CompositionGuardException(__('compositions.errors.pregnancy_periods_unavailable'));
        }
        if (!in_array($this->eventPeriodEnd, $dates, true)) {
            throw new CompositionGuardException(__('compositions.errors.pregnancy_period_not_allowed', ['periods' => implode(', ', $dates)]));
        }
    }

    /**
     * Overlaps can shorten a case. A gap or forced renewal starts a new case.
     *
     * @throws CompositionGuardException
     */
    public function assertContinuationAllowed(string $caseStart, string $previousEnd): void
    {
        $start = $this->periodDate($this->eventPeriodStart);
        $nextDay = $this->periodDate($previousEnd)->addDay();
        if ($this->category === CompositionCategory::PREGNANCY->value && !$start->isSameDay($nextDay)) {
            throw new CompositionGuardException(__('compositions.errors.pregnancy_start'));
        }
        if (!$this->isForceRenew && $start->lte($nextDay)) {
            $limit = config("composition.case_days.$this->category", config('composition.case_days.default'));
            $first = $this->periodDate($caseStart);
            if ($this->periodDate($this->eventPeriodEnd)->gte($first->addDays($limit))) {
                throw new CompositionGuardException(__('compositions.errors.case_limit', compact('limit')));
            }
            $start = $start->min($first);
        }
        if ($this->treatmentViolation && $this->periodDate($this->treatmentViolationDate)->lt($start)) {
            throw new CompositionGuardException(__('compositions.errors.violation_before_case'));
        }
    }

    /**
     * A clarification preserves the case findings. The clinician chooses force renewal separately.
     *
     * @throws CompositionGuardException
     */
    public function assertClarificationAllowed(FormData $expected): void
    {
        if ($this->eventPeriodStart !== $expected->eventPeriodStart
            || $this->eventPeriodEnd !== $expected->eventPeriodEnd
            || $this->isAccident !== $expected->isAccident
            || $this->isIntoxicated !== $expected->isIntoxicated
            || $this->isForeignTreatment !== $expected->isForeignTreatment
            || $this->treatmentViolation !== $expected->treatmentViolation
            || $this->treatmentViolationDate !== $expected->treatmentViolationDate) {
            throw new CompositionGuardException(__('compositions.errors.related_not_clarifiable'));
        }
    }

    /**
     * Use the same case period, findings and first violation for prefill and submission checks.
     * The last conclusion supplies the replacement target and end date.
     *
     * @param  Collection<int, FormData>  $case  Oldest document first.
     */
    public function clarificationValues(Collection $case): FormData
    {
        $expected = clone $case->last();
        $expected->eventPeriodStart = $case->first()->eventPeriodStart;
        $expected->isAccident = $case->contains('isAccident', true);
        $expected->isIntoxicated = $case->contains('isIntoxicated', true);
        $expected->isForeignTreatment = false;
        $expected->isForceRenew = false;
        $violation = $case->first(fn(FormData $item) => filled($item->treatmentViolation));
        $expected->treatmentViolation = $violation?->treatmentViolation;
        $expected->treatmentViolationDate = $violation?->treatmentViolationDate;

        return $expected;
    }

    /**
     * A continuation starts a new period. A clarification preserves the previous case findings.
     */
    public function prefill(FormData $previous, bool $continue): void
    {
        $this->fill($previous);
        $this->sectionFocusUuid = $this->requiresCaregiver()
            ? $previous->sectionFocusUuid : $this->subjectUuid;
        $this->relatesToCode = 'replaces';

        if ($continue) {
            $this->relatesToCode = 'appends';
            $this->isForceRenew = false;
            $this->eventPeriodStart = $previous->eventPeriodEnd
                ? $this->periodDate($previous->eventPeriodEnd)->addDay()->format(config('app.date_format'))
                : '';
            $this->eventPeriodEnd = '';
            $this->treatmentViolation = null;
            $this->treatmentViolationDate = null;
        }
    }

    /**
     * Reset the time to midnight so a period starting today never compares as a future date.
     */
    private function periodDate(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!' . config('app.date_format'), $date);
    }
}
