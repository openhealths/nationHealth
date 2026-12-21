<?php

declare(strict_types=1);

namespace App\Livewire\Composition;

use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionType;
use App\Livewire\Composition\Forms\CompositionNewbornForm;
use App\Livewire\Composition\Forms\CompositionTempDisabilityForm;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Traits\FormTrait;
use App\Traits\ResolvesDictionaryLabels;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

class CompositionView extends BaseCompositionComponent
{
    use FormTrait;
    use ResolvesDictionaryLabels;
    use ReviewsComposition;

    public CompositionNewbornForm|CompositionTempDisabilityForm $form;
    #[Locked]
    public ?string $asyncJobId = null;
    #[Locked]
    public string $motherFullName = '';
    #[Locked]
    public string $newbornFullName = '';
    #[Locked]
    public string $caregiverFullName = '';

    protected array $dictionaryNames = ['POSITION'];

    #[Computed]
    public function genderOptions(): array
    {
        return $this->form instanceof CompositionNewbornForm ? $this->form->genderOptions() : [];
    }

    protected function initializeComponent(): void
    {
        $record = $this->record();
        if (!$record->type) {
            return;
        }
        $operation = $record->latestSubmission;
        if (!$operation?->submissionSnapshot || !in_array($operation->action, [CompositionAction::CREATE, CompositionAction::SIGN], true)
            || Auth::user()->cannot('viewSubmission', [Composition::class, $operation])) {
            $operation = null;
        }
        if ($record->isEditable) {
            // Show saved corrections, not the rejected attempt's snapshot.
            if ($operation) {
                $this->showResult($operation);
            }

            return;
        }
        if ($operation || $record->hasReadContext) {
            $this->form = $record->type === CompositionType::NEWBORN
                ? new CompositionNewbornForm($this, 'form') : new CompositionTempDisabilityForm($this, 'form');
            $this->loadReview($record, $operation);
        }
    }

    protected function storagePatient(): Person|Preperson
    {
        return $this->personId && $this->conclusionType() === CompositionType::NEWBORN
            ? $this->record()->preperson : $this->patient();
    }

    public function render(): View
    {
        if ($this->selectedEncounter) {
            return view('livewire.composition.form', [
                'readonly' => true,
                'signing' => false,
                'newborn' => $this->conclusionType() === CompositionType::NEWBORN,
                'labels' => 'compositions.create_' . strtolower($this->conclusionType()->value),
            ]);
        }

        return view('livewire.composition.view', ['record' => $this->record()]);
    }
}
