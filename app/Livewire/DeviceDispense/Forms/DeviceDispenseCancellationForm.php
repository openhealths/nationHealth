<?php

declare(strict_types=1);

namespace App\Livewire\DeviceDispense\Forms;

use App\Livewire\EncounterPackage\Forms\EncounterCancellationForm;
use App\Rules\InDictionary;

class DeviceDispenseCancellationForm extends EncounterCancellationForm
{
    public string $statusReason = '';

    /**
     * @inheritDoc
     */
    public function cancellationRules(): array
    {
        return [
            ...parent::cancellationRules(),
            'statusReason' => [
                'required',
                'string',
                new InDictionary('device_dispense_mark_in_error_reasons'),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function resetCancellationFields(): void
    {
        parent::resetCancellationFields();
        $this->statusReason = '';
    }

    /**
     * @inheritDoc
     */
    public function validationAttributes(): array
    {
        return [
            ...parent::validationAttributes(),
            'statusReason' => __('device-dispenses.status_reason'),
        ];
    }
}
