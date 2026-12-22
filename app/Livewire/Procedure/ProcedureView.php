<?php

declare(strict_types=1);

namespace App\Livewire\Procedure;

use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Models\Person\Person;
use App\Models\Preperson;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

class ProcedureView extends ProcedureEdit
{
    /**
     * Edit page of a draft that is not waiting for eHealth.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $editUrl = null;

    /**
     * Load the procedure for viewing, offering its edit page while it can still be changed.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person|null  $person
     * @param  Preperson|null  $preperson
     * @param  Procedure|null  $procedure
     * @return void
     */
    public function mount(
        LegalEntity $legalEntity,
        ?Person $person = null,
        ?Preperson $preperson = null,
        ?Procedure $procedure = null,
    ): void {
        parent::mount($legalEntity, $person, $preperson, $procedure);

        // The edit page leaves only a draft that is not waiting for eHealth editable
        $this->editUrl = $this->isReadonly ? null : $this->editPageUrl();

        $this->isReadonly = true;
    }

    /**
     * Offer the edit page once eHealth rejected the submitted procedure, which stays a draft to fix.
     *
     * @return void
     */
    #[On('submission-rejected')]
    public function offerEditing(): void
    {
        $this->editUrl = $this->editPageUrl();
    }

    /**
     * Get the edit page of the procedure.
     *
     * @return string
     */
    private function editPageUrl(): string
    {
        return route(
            $this->prepersonId !== null ? 'prepersons.procedure.edit' : 'procedure.edit',
            $this->prepersonId !== null
                ? [legalEntity(), 'preperson' => $this->prepersonId, 'procedure' => $this->procedureId]
                : [legalEntity(), 'person' => $this->personId, 'procedure' => $this->procedureId],
        );
    }

    /**
     * Render the procedure form, which is readonly here.
     *
     * @return View
     */
    public function render(): View
    {
        // The dictionaries are reloaded on every request, so observations given as reasons are named here
        foreach ($this->form->procedure['reasonReferences'] ?? [] as $reference) {
            if ($reference['type'] !== 'observation' || $reference['codeSystem'] === null) {
                continue;
            }

            $description = dictionary()->basics()
                ->descriptionAt($reference['codeSystem'], $reference['codeCode'], $reference['ehealthInsertedAt']);

            if ($description !== null) {
                $this->dictionaries[$reference['codeSystem']][$reference['codeCode']] = $description;
            }
        }

        return view('livewire.procedure.procedure-view');
    }
}
