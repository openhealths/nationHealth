<?php

declare(strict_types=1);

namespace App\Livewire\Composition\Forms;

use App\Core\BaseForm;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

class CompositionCancellationForm extends BaseForm
{
    #[Locked]
    public string $compositionUuid = '';

    #[Locked]
    public string $reasonDictionary = '';

    public string $reason = '';

    public string $reasonText = '';

    public function cancellationRules(array $allowedReasons): array
    {
        return [
            'reason' => ['required', 'string', Rule::in(array_keys($allowedReasons))],
            'reasonText' => ['required', 'string', 'max:2000'],
        ];
    }

    public function resetCancellationFields(): void
    {
        $this->reset();
    }
}
