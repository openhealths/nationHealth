<?php

declare(strict_types=1);

namespace App\Livewire\Referral\Forms;

use App\Enums\MedicalProgram\Type;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Form;

class TakeIntoWorkForm extends Form
{
    /**
     * UUID of the referral being taken into work.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $referralUuid = null;

    public string $programId = '';

    /**
     * Fill the form for the given search result. The referral program is preselected while it is active.
     *
     * @param  array  $referral
     * @return void
     */
    public function fillFromReferral(array $referral): void
    {
        $this->reset();

        $programId = (string) data_get($referral, 'program.identifier.value');

        $this->referralUuid = $referral['id'];
        $this->programId = array_key_exists($programId, $this->programOptions()) ? $programId : '';
    }

    /**
     * Active medical programs for services, name by UUID.
     *
     * @return array<string, string>
     */
    public function programOptions(): array
    {
        return dictionary()->medicalPrograms()
            ->where('is_active', true)
            ->where('type', Type::SERVICE->value)
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Rules for taking a referral into work: Use Service Request requires a medical program.
     * Not named rules(), so that validating a whole component does not require a program while the window is closed.
     *
     * @return array
     */
    public function rulesForTakingIntoWork(): array
    {
        return [
            'programId' => ['required', Rule::in(array_keys($this->programOptions()))],
        ];
    }

    /**
     * Redefine field names for error messages.
     *
     * @return array<string, string>
     */
    public function validationAttributes(): array
    {
        return [
            'programId' => __('referrals.modals.take_into_work.program_label'),
        ];
    }
}
