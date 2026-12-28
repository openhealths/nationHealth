<?php

declare(strict_types=1);

namespace App\Livewire\Composition;

use Illuminate\View\View;

class CompositionEdit extends BaseCompositionComponent
{
    public function render(): View
    {
        return view('livewire.composition.edit', [
            'composition' => $this->record(),
            'patient' => $this->patient(),
        ]);
    }
}
