<?php

declare(strict_types=1);

namespace App\Livewire\Composition\Forms;

use App\Core\BaseForm;
use Livewire\Attributes\Locked;

abstract class BaseCompositionForm extends BaseForm
{
    #[Locked]
    public string $subjectUuid = '';

    #[Locked]
    public bool $isUnidentified = false;

    #[Locked]
    public string $sectionFocusUuid = '';

    #[Locked]
    public string $encounterUuid = '';

    #[Locked]
    public ?string $informWithUuid = null;

    public string $category = '';

    /** A mother or caregiver has her own identity even when the subject is unidentified. */
    public function isFocusUnidentified(): bool
    {
        return $this->isUnidentified && $this->sectionFocusUuid === $this->subjectUuid;
    }

    public function rules(): array
    {
        return [
            'subjectUuid' => ['required', 'uuid'],
            'sectionFocusUuid' => ['required', 'uuid'],
            'encounterUuid' => ['required', 'uuid'],
            'informWithUuid' => ['nullable', 'uuid'],
        ];
    }
}
