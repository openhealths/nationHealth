<?php

declare(strict_types=1);

namespace App\Livewire\Composition;

use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\Preperson;
use Livewire\Component;

class CompositionCreateNewbornNew extends Component
{
    public function mount(LegalEntity $legalEntity, ?Person $person = null, ?Preperson $preperson = null): void
    {
    }
}
