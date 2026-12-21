<?php

declare(strict_types=1);

namespace App\Livewire\Composition;

use App\Classes\eHealth\Api\Responses\Collections\CompositionDetails;
use App\Classes\eHealth\EHealth;
use App\Dto\Composition\Newborn\DraftForm;
use App\Dto\Composition\Newborn\Ehealth as EhealthData;
use App\Dto\Composition\Newborn\Form as FormData;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Livewire\Composition\Forms\CompositionNewbornForm;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

class CompositionCreateNewborn extends BaseCompositionCreate
{
    public CompositionNewbornForm $form;

    #[Locked]
    public string $motherFullName = '';

    #[Locked]
    public string $newbornFullName = '';

    protected array $dictionaryNames = ['POSITION'];

    #[Computed]
    public function genderOptions(): array
    {
        return $this->form->genderOptions();
    }

    #[Computed]
    public function needsMother(): bool
    {
        return $this->form->sectionFocusUuid === '';
    }

    #[Computed]
    public function needsNewborn(): bool
    {
        return $this->form->subjectUuid === '';
    }

    #[Computed]
    public function hasExistingActiveBirthConclusion(): bool
    {
        return $this->form->subjectUuid !== '' && Repository::composition()->hasActiveBirthConclusion($this->form->subjectUuid);
    }

    public function selectMother(Person $person): void
    {
        if ($this->prepersonId === null || $this->isReadonly || !$person->uuid) {
            return;
        }

        if (!$this->checkCounterpartSearchPermission()) {
            return;
        }

        $this->form->sectionFocusUuid = $person->uuid;
        $this->motherFullName = $person->fullName;
        $this->reset('showCounterpartSearch', 'counterpartQuery', 'counterpartSearchTerm', 'acknowledgedMissingAuthMethod');
        unset($this->counterpartMatches, $this->needsMother);
        if ($this->selectedEncounter) {
            $this->form->informWithUuid = null;
            $this->loadAuthMethods();

            return;
        }
        $this->initializeEncounterPicker();
    }

    public function clearMother(): void
    {
        if ($this->prepersonId === null || $this->isReadonly) {
            return;
        }

        $this->form->sectionFocusUuid = '';
        $this->motherFullName = '';
        $this->reset('counterpartQuery', 'counterpartSearchTerm', 'acknowledgedMissingAuthMethod');
        $this->form->informWithUuid = null;
        $this->authMethods = [];
        $this->form->encounterUuid = '';
        $this->selectedEncounter = null;
        unset($this->needsMother, $this->counterpartMatches);
    }

    public function selectNewborn(Preperson $preperson): void
    {
        if (!$this->needsNewborn || $this->personId === null || $this->isReadonly) {
            return;
        }

        $access = Gate::inspect('writeForPreperson', [Composition::class, $preperson]);
        if ($access->denied() || !$preperson->uuid) {
            Session::flash('error', $access->message() ?? __('preperson.policy.create_medical_events'));

            return;
        }

        $this->fillNewborn($preperson);
        $this->reset('showCounterpartSearch', 'counterpartQuery', 'counterpartSearchTerm');
        unset($this->counterpartMatches, $this->needsNewborn, $this->availableEncounters, $this->hasExistingActiveBirthConclusion);

        $this->initializeEncounterPicker();
    }

    public function clearNewborn(): void
    {
        if ($this->compositionId || $this->personId === null || $this->isReadonly) {
            return;
        }

        $this->reset('loadedEncounters', 'nextEncounterPage', 'acknowledgedMissingAuthMethod');
        $this->form->subjectUuid = '';
        $this->newbornFullName = '';
        $this->form->newbornBirthDate = '';
        $this->form->newbornSex = '';
        $this->form->encounterUuid = '';
        $this->form->informWithUuid = null;
        $this->authMethods = [];
        $this->selectedEncounter = null;
        unset($this->needsNewborn, $this->counterpartMatches, $this->availableEncounters, $this->hasExistingActiveBirthConclusion);
    }

    public function skipAuthMethod(): void
    {
        if ($this->isReadonly || !$this->assertCounterpartReadyForEncounter() || !$this->selectedEncounter) {
            return;
        }

        if (!$this->hasPrimaryAuthenticationMethod()) {
            $this->loadAuthMethods();
        }
        if (!$this->hasPrimaryAuthenticationMethod()) {
            Session::flash('error', __('compositions.errors.primary_auth_method_required'));
            $this->form->informWithUuid = null;
            $this->acknowledgedMissingAuthMethod = false;

            return;
        }

        parent::skipAuthMethod();
    }

    protected function compositionForm(): CompositionNewbornForm
    {
        return $this->form;
    }

    protected function ehealthDtoClass(): string
    {
        return EhealthData::class;
    }

    protected function initializeCreation(): void
    {
        $patient = $this->patient();
        if ($patient instanceof Preperson) {
            $this->fillNewborn($patient);
        } else {
            $this->form->sectionFocusUuid = $patient->uuid;
            $this->motherFullName = $patient->fullName;
        }
    }

    protected function fillDraft(Composition $record): void
    {
        $record->loadMissing(['subject', 'sectionFocus', 'preperson']);
        $this->form->fill(objectMapper()->map($record, DraftForm::class));
        $this->newbornFullName = $record->preperson->fullName;
        $this->motherFullName = $this->focusPersonName();
    }

    protected function fillNewborn(Preperson $newborn): void
    {
        $this->form->fill(objectMapper()->map($newborn, FormData::class));
        $this->newbornFullName = $newborn->fullName;
    }

    protected function searchesForNewborn(): bool
    {
        return $this->needsNewborn;
    }

    protected function assertCounterpartReadyForEncounter(): bool
    {
        if ($this->needsMother || $this->needsNewborn) {
            Session::flash('error', __('compositions.errors.counterpart_required_before_encounter'));

            return false;
        }

        return true;
    }

    protected function hasPrimaryAuthenticationMethod(): bool
    {
        return collect($this->authMethods)->contains(
            static fn(array $method): bool => in_array($method['type'] ?? null, ['OTP', 'OFFLINE'], true),
        );
    }

    protected function storagePatient(): Preperson
    {
        if ($this->patient() instanceof Preperson) {
            return $this->patient();
        }

        return Preperson::whereUuid($this->encounterSubjectUuid())->firstOrFail();
    }

    /**
     * TV 3.8.1.3 — a newborn may hold only one birth conclusion that is not in error.
     *
     * @throws CompositionGuardException
     */
    protected function assertSubmissionAllowed(): void
    {
        $newborn = $this->storagePatient();
        if (($newborn->birthDate && $this->form->newbornBirthDate !== $newborn->birthDate)
            || ($newborn->gender && $this->form->newbornSex !== $newborn->gender->value)
            || \Carbon\CarbonImmutable::parse($this->form->newbornBirthDate)->lt(today()->subDays(config('composition.start_days.LIVE_BIRTH')))) {
            throw new CompositionGuardException(__('compositions.errors.newborn_demographics'));
        }
        if ($this->hasExistingActiveBirthConclusion) {
            throw new CompositionGuardException(__('compositions.errors.newborn_duplicate'));
        }

        try {
            $compositions = EHealth::composition()->getBySearchParams([
                'subject' => $this->encounterSubjectUuid(),
                'type' => CompositionType::NEWBORN->value,
            ])->validate();
            $existsRemotely = $compositions->contains(
                static fn(CompositionDetails $item): bool => CompositionStatus::fromEHealth($item->get('status')) !== CompositionStatus::ENTERED_IN_ERROR,
            );
        } catch (EHealthConnectionException|EHealthException|ValidationException $exception) {
            Log::error('Could not verify whether the newborn already has a birth conclusion', [
                'preperson' => $this->encounterSubjectUuid(),
                'error' => $exception->getMessage(),
            ]);

            throw new CompositionGuardException(__('compositions.errors.newborn_duplicate_unverifiable'));
        }

        if ($existsRemotely) {
            throw new CompositionGuardException(__('compositions.errors.newborn_duplicate'));
        }
        $this->loadAuthMethods();
        if (!$this->hasPrimaryAuthenticationMethod()) {
            throw new CompositionGuardException(__('compositions.errors.primary_auth_method_required'));
        }
    }

    public function render(): View
    {
        return view('livewire.composition.composition-create-newborn');
    }
}
