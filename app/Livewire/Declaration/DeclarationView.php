<?php

declare(strict_types=1);

namespace App\Livewire\Declaration;

use App\Models\Declaration;
use App\Models\LegalEntity;
use Carbon\CarbonImmutable;
use Illuminate\View\View;
use Livewire\Component;

class DeclarationView extends Component
{
    /**
     * Declaration data with the needed relation data.
     *
     * @var Declaration
     */
    protected Declaration $declaration;

    public array $dictionary;

    /**
     * DECLARATION_REASONS dictionary (status change reasons) keyed by code.
     *
     * @var array
     */
    public array $declarationReasons;

    /**
     * Declaration content.
     *
     * @var string
     */
    public string $printableContent;

    public function mount(LegalEntity $legalEntity, Declaration $declaration): void
    {
        // The page only names stored values, in the wording they had when the declaration was created.
        // The creation moment is stored in UTC without an offset and the model has no cast for it.
        $insertedAt = CarbonImmutable::parse($declaration->insertedAt, 'UTC');

        $this->dictionary = dictionary()->basics()
            ->byName('POSITION', onlyActive: false)
            ->asCodeDescription($insertedAt)
            ->toArray();
        $this->declarationReasons = dictionary()->basics()
            ->byName('DECLARATION_REASONS', onlyActive: false)
            ->asCodeDescription($insertedAt)
            ->toArray();

        $this->declaration = $declaration->load([
            'declarationRequest:id,data_to_be_signed,parent_declaration_uuid',
            'employee',
            'person:id,birth_date',
            'person.names',
            'employee.party:id,last_name,first_name,second_name',
            'division:id,name',
        ]);

        $this->printableContent = $this->declaration->declarationRequest->dataToBeSigned['content'] ?? '';
    }

    public function render(): View
    {
        return view('livewire.declaration.declaration-view')->with('declaration', $this->declaration);
    }
}
