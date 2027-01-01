<?php

declare(strict_types=1);

namespace App\Livewire\EncounterPackage;

use App\Enums\Person\EncounterStatus;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\Person\Person;
use App\Models\Preperson;
use Carbon\CarbonInterface;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

class EncounterPackageView extends EncounterPackageEdit
{
    /**
     * Edit page of a draft that is not waiting for eHealth.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $editUrl = null;

    /**
     * Creation moment of the encounter shown, read while the page is mounted.
     *
     * @var string|null
     */
    protected ?string $encounterInsertedAt = null;

    /**
     * Load the encounter package for viewing, offering its edit page while it can still be changed.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Encounter  $encounter
     * @param  Person|null  $person
     * @param  Preperson|null  $preperson
     * @return void
     */
    public function mount(LegalEntity $legalEntity, Encounter $encounter, ?Person $person = null, ?Preperson $preperson = null): void
    {
        $this->encounterInsertedAt = $encounter->ehealth_inserted_at;

        parent::mount($legalEntity, $encounter, $person, $preperson);

        // The edit page leaves only a draft that is not waiting for eHealth editable
        $this->editUrl = $this->isReadonly ? null : $this->editPageUrl();

        $this->isReadonly = true;
    }

    /**
     * Offer the additional actions once the submitted encounter was processed and finished. What is processed for
     * an encounter finished before is a cancellation, so the page reloads to show the records as they now are.
     *
     * @return void
     */
    #[On('submission-processed')]
    public function showAdditionalActions(): void
    {
        if ($this->isFinished) {
            $this->redirectRoute(
                $this->prepersonId !== null ? 'prepersons.encounters.package.show' : 'persons.encounters.package.show',
                $this->prepersonId !== null
                    ? [legalEntity(), 'preperson' => $this->prepersonId, 'encounter' => $this->encounterId]
                    : [legalEntity(), 'person' => $this->personId, 'encounter' => $this->encounterId],
                navigate: true,
            );

            return;
        }

        $this->isFinished = Encounter::whereKey($this->encounterId)->value('status') === EncounterStatus::FINISHED;
        if ($this->isFinished) {
            $this->promptReferralCompletion();
        }
    }

    /**
     * Offer the edit page once eHealth rejected the submitted package, which stays a draft to fix.
     * An encounter whose cancellation was rejected stays finished and cannot be edited.
     *
     * @return void
     */
    #[On('submission-rejected')]
    public function offerEditing(): void
    {
        if (!$this->isFinished) {
            $this->editUrl = $this->editPageUrl();
        }
    }

    /**
     * Name the codes of the package as they read when the encounter was created.
     *
     * @param  CarbonInterface|string|null  $at
     * @return void
     */
    protected function getDictionary(CarbonInterface|string|null $at = null): void
    {
        parent::getDictionary($at ?? $this->encounterInsertedAt);

        // The cancellation modal of this page offers the reasons as choices, so only those still in use are listed
        $this->dictionaries['eHealth/cancellation_reasons'] = dictionary()->basics()
            ->byName('eHealth/cancellation_reasons')
            ->asCodeDescription()
            ->toArray();
    }

    /**
     * Get the edit page of the encounter.
     *
     * @return string
     */
    private function editPageUrl(): string
    {
        return route(
            $this->prepersonId !== null ? 'prepersons.encounters.edit' : 'persons.encounters.edit',
            $this->prepersonId !== null
                ? [legalEntity(), 'preperson' => $this->prepersonId, 'encounter' => $this->encounterId]
                : [legalEntity(), 'person' => $this->personId, 'encounter' => $this->encounterId],
        );
    }

    /**
     * Render the encounter package form, which is readonly here.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.encounter-package.encounter-package-view');
    }
}
