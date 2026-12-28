<?php

declare(strict_types=1);

namespace App\Livewire\Composition\Forms;

use App\Enums\Composition\CompositionCategory;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

class CompositionNewbornForm extends BaseCompositionForm
{
    #[Locked]
    public bool $isUnidentified = true;

    #[Locked]
    public string $category = CompositionCategory::LIVE_BIRTH->value;

    public string $newbornBirthDate = '';

    public string $newbornSex = '';

    public function genderOptions(): array
    {
        return dictionary()->basics()->byName('GENDER')->asCodeDescription()->all();
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'category' => ['required', Rule::in([CompositionCategory::LIVE_BIRTH->value])],
            'newbornBirthDate' => ['required', 'date_format:' . config('app.date_format'), 'before_or_equal:today'],
            'newbornSex' => ['required', Rule::in(array_keys($this->genderOptions()))],
        ];
    }

    public function validationAttributes(): array
    {
        return [
            'newbornBirthDate' => __('compositions.fields.newborn_birth_date'),
            'newbornSex' => __('compositions.fields.newborn_sex'),
        ];
    }
}
