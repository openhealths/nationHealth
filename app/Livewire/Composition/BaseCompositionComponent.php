<?php

declare(strict_types=1);

namespace App\Livewire\Composition;

use App\Enums\Composition\CompositionType;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use App\Models\Preperson;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

abstract class BaseCompositionComponent extends Component
{
    #[Locked]
    public ?int $personId = null;

    #[Locked]
    public ?int $prepersonId = null;

    #[Locked]
    public string $patientFullName;

    #[Locked]
    public ?int $compositionId = null;

    private Person|Preperson|null $routePatient = null;

    private ?Composition $record = null;

    public function mount(LegalEntity $legalEntity, ?Person $person = null, ?Preperson $preperson = null, ?Composition $composition = null): void
    {
        $this->personId = $person?->id;
        $this->prepersonId = $preperson?->id;
        $this->routePatient = $person ?? $preperson;
        $this->patientFullName = $this->routePatient->fullName;
        $this->record = $composition;
        $this->compositionId = $composition?->id;
        $this->initializeComponent();
    }

    /** Build a clean creation URL on the same patient card. */
    #[Computed]
    public function createUrl(): string
    {
        $family = $this->prepersonId ? 'prepersons' : 'persons';
        $type = $this->conclusionType()->routeSegment();

        return route("$family.compositions.$type.create", [legalEntity(), $this->prepersonId ?? $this->personId]);
    }

    protected function initializeComponent(): void {}

    protected function conclusionType(): CompositionType
    {
        return $this->record()->type;
    }

    protected function redirectToView(): void
    {
        $family = $this->prepersonId ? 'prepersons' : 'persons';
        $this->redirectRoute("$family.compositions.view", [legalEntity(), $this->patient(), $this->compositionId]);
    }

    protected function storagePatient(): Person|Preperson
    {
        return $this->patient();
    }

    protected function authorizedStoragePatient(): Person|Preperson
    {
        $patient = $this->storagePatient();
        if ($patient instanceof Preperson) {
            $this->authorize('writeForPreperson', [Composition::class, $patient]);
        }

        return $patient;
    }

    /** The card that opened the wizard may be the mother's, not the subject's. */
    protected function patient(): Person|Preperson
    {
        return $this->routePatient ??= $this->prepersonId !== null
            ? Preperson::findOrFail($this->prepersonId)
            : Person::findOrFail($this->personId);
    }

    protected function record(): Composition
    {
        return $this->record ??= Composition::findOrFail($this->compositionId);
    }
}
