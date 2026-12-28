<?php

declare(strict_types=1);

namespace App\Livewire\Composition;

use App\Classes\eHealth\EHealth;
use App\Dto\Composition\Model as CompositionData;
use App\Dto\Composition\TempDisability\DraftForm;
use App\Dto\Composition\TempDisability\Ehealth as EhealthData;
use App\Dto\Composition\TempDisability\Form as FormData;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Livewire\Composition\Forms\CompositionTempDisabilityForm;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Models\Relations\ConfidantPerson;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class CompositionCreateTempDisability extends BaseCompositionCreate
{
    public CompositionTempDisabilityForm $form;

    #[Locked]
    public string $caregiverFullName = '';

    /** Previous conclusion this one replaces (TV 3.8.2.12). */
    #[Locked, Url]
    public ?string $refineFrom = null;

    /** Previous conclusion this one continues (TV 3.8.2.5.4). */
    #[Locked, Url]
    public ?string $continueFrom = null;

    protected array $dictionaryNames = ['POSITION'];

    /**
     * An unidentified patient may need an ERLN acknowledgement even after notification is skipped.
     */
    #[Computed]
    public function isReadyToSave(): bool
    {
        return parent::isReadyToSave() && !$this->requiresUnidentifiedErlnWarning;
    }

    /**
     * Whether the unidentified-patient ERLN warning must be acknowledged first (TV 3.8.2.6.1).
     */
    #[Computed]
    public function requiresUnidentifiedErlnWarning(): bool
    {
        return $this->form->needsErlnAcknowledgment() && !$this->form->acknowledgedUnidentifiedErln;
    }

    /**
     * Validity periods allowed for a pregnancy conclusion (TV 3.8.2.5.4).
     *
     * A new pregnancy conclusion and a continuation use different MC settings.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function pregnancyPeriodOptions(): array
    {
        return $this->form->allowedPregnancyEndDates();
    }

    /**
     * Load active representatives only while the authorized caregiver picker is open.
     *
     * @return Collection<int, ConfidantPerson>
     */
    #[Computed]
    public function representatives(): Collection
    {
        if (!$this->personId || !$this->form->requiresCaregiver() || !$this->showCounterpartSearch
            || !$this->checkCounterpartSearchPermission(notify: false) || Auth::user()->cannot('view', ConfidantPerson::class)) {
            return collect();
        }

        return $this->patient()->confidantPersons()->with(['person.names', 'person.phones', 'person.documents', 'documentsRelationship'])
            ->get()->filter(fn(ConfidantPerson $relation) => $relation->isActive && $relation->person?->uuid && $relation->personId !== $this->personId);
    }

    /**
     * Keep a selected caregiver across care categories. Other categories use the patient as the focus.
     */
    public function updatedFormCategory(): void
    {
        if ($this->isReadonly) {
            return;
        }

        $this->form->resetCategoryDependentFields();
        $requiresCaregiver = $this->form->requiresCaregiver();
        $hasSeparateFocus = $this->form->sectionFocusUuid !== $this->form->subjectUuid;
        if ($requiresCaregiver !== $hasSeparateFocus) {
            $this->changeFocus($requiresCaregiver ? '' : $this->form->subjectUuid);
        }

        unset($this->pregnancyPeriodOptions, $this->requiresUnidentifiedErlnWarning, $this->isReadyToSave);
    }

    /**
     * The selected pregnancy end date belongs to the old start date and duration.
     */
    public function updatedFormEventPeriodStart(): void
    {
        if (!$this->isReadonly && $this->form->category === CompositionCategory::PREGNANCY->value) {
            $this->form->eventPeriodEnd = '';
        }
        unset($this->pregnancyPeriodOptions);
    }

    /**
     * A caregiver must be an identified person other than the patient receiving care.
     */
    public function selectCaregiver(Person $caregiver): void
    {
        if (!$this->form->requiresCaregiver() || $this->isReadonly) {
            return;
        }

        if (!$this->checkCounterpartSearchPermission()) {
            return;
        }

        if (!$caregiver->uuid || $caregiver->uuid === $this->form->subjectUuid) {
            $this->addError('caregiver', __('compositions.errors.invalid_caregiver'));

            return;
        }

        $this->changeFocus($caregiver->uuid, $caregiver->fullName);
    }

    /**
     * Clear the notification choice along with the caregiver so it cannot be reused.
     */
    public function clearCaregiver(): void
    {
        if ($this->form->requiresCaregiver() && !$this->isReadonly) {
            $this->changeFocus('');
        }
    }

    /**
     * Record the warning only for the current editable category.
     */
    public function acknowledgeUnidentifiedErln(): void
    {
        if ($this->isReadonly) {
            return;
        }

        $this->form->acknowledgedUnidentifiedErln = $this->form->needsErlnAcknowledgment();
        unset($this->requiresUnidentifiedErlnWarning, $this->isReadyToSave);
    }

    /**
     * Expose the disability fields to the shared draft and submission workflow.
     */
    protected function compositionForm(): CompositionTempDisabilityForm
    {
        return $this->form;
    }

    /**
     * @return class-string<EhealthData> Outgoing payload for a disability conclusion.
     */
    protected function ehealthDtoClass(): string
    {
        return EhealthData::class;
    }

    /**
     * Resolve any previous conclusion before an encounter loads the recipient's notification methods.
     */
    protected function initializeCreation(): void
    {
        abort_if(filled($this->continueFrom) && filled($this->refineFrom), 404);

        $this->form->subjectUuid = $this->patient()->uuid;
        $this->form->isUnidentified = $this->patient() instanceof Preperson;

        // The patient is their own incapacitated person unless a care category says otherwise.
        $this->form->sectionFocusUuid = $this->form->subjectUuid;
        $this->form->category = isset($this->form->categoryOptions()[CompositionCategory::SICKNESS->value])
            ? CompositionCategory::SICKNESS->value : '';

        $this->applyRelatedConclusion();

        $this->initializeEncounterPicker();

        if ($this->form->sectionFocusUuid !== $this->form->subjectUuid) {
            $this->caregiverFullName = $this->focusPersonName();
        }
    }

    /**
     * Restore the saved choices without reapplying defaults from the previous conclusion.
     */
    protected function fillDraft(Composition $record): void
    {
        $record->loadMissing(['subject', 'sectionFocus', 'categoryConcept.coding', 'events.period', 'relatedIdentifiers']);
        $this->form->fill(objectMapper()->map($record, DraftForm::class));
        if ($this->form->requiresCaregiver()) {
            $this->caregiverFullName = $this->focusPersonName();
        }
    }

    /**
     * An unidentified patient has no notification methods, but their caregiver can have one.
     */
    protected function authenticationSubjectUuid(): ?string
    {
        if ($this->form->isFocusUnidentified()) {
            return null;
        }

        return parent::authenticationSubjectUuid();
    }

    /**
     * Supply missing dates after encounter selection without overwriting a prefilled period.
     */
    protected function prepareDetails(): void
    {
        $this->form->applyDefaultPeriodDates();
        unset($this->pregnancyPeriodOptions);
    }

    /**
     * The previous conclusion or selected notification method may have changed since the draft was opened.
     * Recheck the predecessor for continuations and clarifications (TV 3.8.2.12, 3.8.2.13).
     *
     * @throws CompositionGuardException
     */
    protected function assertSubmissionAllowed(): void
    {
        $this->form->assertPeriodAllowed();
        if (filled($this->form->relatesToTargetUuid)) {
            $this->assertRelatedConclusionUsable($this->form->relatesToTargetUuid, $this->form->isContinuation());
        }
        if ($this->form->informWithUuid) {
            $this->loadAuthMethods();
        }
    }

    /**
     * A method chosen for one recipient cannot be reused for another.
     */
    protected function changeFocus(string $uuid, string $name = ''): void
    {
        $this->form->sectionFocusUuid = $uuid;
        $this->caregiverFullName = $name;
        $this->reset('showCounterpartSearch', 'counterpartQuery', 'counterpartSearchTerm', 'acknowledgedMissingAuthMethod');
        $this->resetValidation(['form.sectionFocusUuid', 'caregiver']);
        $this->form->informWithUuid = null;
        unset($this->hasAuthenticationChoice, $this->isReadyToSave, $this->representatives);
        if ($this->selectedEncounter !== null) {
            $this->loadAuthMethods();
        }
    }

    /**
     * Prefill a continuation from one record or a clarification from the entire case.
     * An unavailable predecessor leaves the new form independent.
     */
    protected function applyRelatedConclusion(): void
    {
        $continuation = filled($this->continueFrom);
        $previousUuid = $continuation ? $this->continueFrom : $this->refineFrom;

        if ($previousUuid === null) {
            return;
        }

        $previous = Str::isUuid($previousUuid) ? $this->relatedRecord($previousUuid, $continuation) : null;

        if ($previous?->type !== CompositionType::TEMP_DISABILITY || !$previous->category || $previous->status !== CompositionStatus::FINAL
            || !$previous->eventPeriodStartDate || !$previous->eventPeriodEndDate) {
            Session::flash('error', __('compositions.errors.related_not_found'));

            return;
        }

        try {
            $data = $continuation ? objectMapper()->map($previous, FormData::class)
                : $this->clarificationData($this->readableDisabilityCase($previous));
            $this->form->prefill($data, $continuation);
        } catch (CompositionGuardException $exception) {
            Session::flash('error', $exception->getMessage());
        }

        unset($this->pregnancyPeriodOptions);
    }

    /**
     * Map each contributing document to the same date and flag formats used by the form.
     *
     * @param  Collection<int, Composition>  $case  Oldest document first.
     */
    protected function clarificationData(Collection $case): FormData
    {
        $mapper = objectMapper();

        return $this->form->clarificationValues($case->map(fn(Composition $record) => $mapper->map($record, FormData::class)));
    }

    /**
     * Load the conclusion this one continues or clarifies, refusing an unusable chain.
     *
     * @throws CompositionGuardException
     */
    private function assertRelatedConclusionUsable(string $previousUuid, bool $isContinuation): void
    {
        $previous = $this->relatedRecord($previousUuid, $isContinuation);

        if ($previous?->type !== CompositionType::TEMP_DISABILITY) {
            throw new CompositionGuardException(__('compositions.errors.related_not_found'));
        }

        $records = Repository::composition();
        $case = $this->readableDisabilityCase($previous);
        $clarification = !$isContinuation;
        foreach ($case as $record) {
            $fresh = $this->readCaseRecord($record, $record->is($previous));
            if (!$records->matchesDisabilityCaseRecord($record, $fresh, $clarification)) {
                throw new CompositionGuardException(__('compositions.errors.status_changed'));
            }
        }
        if ($isContinuation) {
            $this->form->assertContinuationAllowed($case->first()->eventPeriodStartDate, $previous->eventPeriodEndDate);

            return;
        }

        if ($case->contains('encounterUuid', $this->form->encounterUuid)) {
            throw new CompositionGuardException(__('compositions.errors.new_encounter_required'));
        }
        $this->form->assertClarificationAllowed($this->clarificationData($case));
    }

    /**
     * Check the entire chain before prefilling the form or requesting any remote details.
     *
     * @return Collection<int, Composition>
     * @throws CompositionGuardException
     */
    private function readableDisabilityCase(Composition $previous): Collection
    {
        $case = Repository::composition()->disabilityCase($previous);
        $user = Auth::user();
        if ($case->contains(fn(Composition $record) => $user->cannot('view', $record))) {
            throw new CompositionGuardException(__('compositions.errors.related_unreadable'));
        }

        return $case;
    }

    /**
     * Earlier documents can be amended. The last document must still be final.
     *
     * @throws CompositionGuardException
     */
    private function readCaseRecord(Composition $record, bool $last): CompositionData
    {
        if (!$record->hasReadContext) {
            throw new CompositionGuardException(__('compositions.errors.related_unreadable'));
        }
        try {
            $details = EHealth::composition()->getById(...$record->readContext())->validate();
            $fresh = objectMapper()->map($details, CompositionData::class);
        } catch (EHealthConnectionException|EHealthException|ValidationException $exception) {
            throw new CompositionGuardException(__('compositions.errors.related_unreadable'), previous: $exception);
        }

        if ($last && $fresh->status !== CompositionStatus::FINAL) {
            throw new CompositionGuardException(__('compositions.errors.related_not_final'));
        }
        if ($fresh->typeCode !== CompositionType::TEMP_DISABILITY->value) {
            throw new CompositionGuardException(__('compositions.errors.related_wrong_type'));
        }
        if ($fresh->categoryCode !== $this->form->category) {
            throw new CompositionGuardException(__('compositions.errors.related_category_mismatch'));
        }

        return $fresh;
    }

    /**
     * Clarification crosses a signed merge. Continuation stays on the same clinical subject.
     */
    private function relatedRecord(string $uuid, bool $continuation): ?Composition
    {
        $user = Auth::user();
        $patient = $this->patient();
        if ($continuation) {
            $record = Repository::composition()->findForContinuation($patient, $uuid);

            return $record && $user->can('view', [$record, $patient]) ? $record : null;
        }
        if ($user->cannot('viewClarifications', Composition::class)) {
            return null;
        }
        $record = Repository::composition()->findForClarification($patient, $uuid);

        return $record && $user->can('viewRelated', $record) ? $record : null;
    }

    /**
     * Use the same disability form for creation, draft edits and review.
     */
    public function render(): View
    {
        return view('livewire.composition.composition-create-temp-disability');
    }
}
