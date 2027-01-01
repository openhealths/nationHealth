<?php

declare(strict_types=1);

namespace App\Livewire\DiagnosticReport\Forms;

use App\Core\BaseForm;
use App\Rules\InDictionary;

class DiagnosticReportCancellationForm extends BaseForm
{
    public string $cancellationReason = '';

    public string $explanatoryLetter = '';

    public function cancellationRules(): array
    {
        return [
            'cancellationReason' => ['required', 'string', new InDictionary('eHealth/cancellation_reasons')],
            'explanatoryLetter' => ['required', 'string', 'max:255'],
        ];
    }

    public function resetCancellationFields(): void
    {
        $this->cancellationReason = '';
        $this->explanatoryLetter = '';
    }

    /**
     * Redefine field names for error messages.
     *
     * @return array
     */
    public function validationAttributes(): array
    {
        return [
            'cancellationReason' => __('medical-events.cancel_modal.reason_label'),
            'explanatoryLetter' => __('medical-events.cancel_modal.explanation_label'),
        ];
    }

    protected function rules(): array
    {
        return $this->cancellationRules();
    }
}
