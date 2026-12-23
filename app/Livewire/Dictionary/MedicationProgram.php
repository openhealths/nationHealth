<?php

declare(strict_types=1);

namespace App\Livewire\Dictionary;

use App\Core\Arr;
use App\Enums\MedicalProgram\Type;
use App\Enums\User\Role;
use App\Models\LegalEntity;
use App\Traits\FormTrait;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Component;

class MedicationProgram extends Component
{
    use FormTrait;

    /**
     * Active medical programs filtered by user role and speciality
     *
     * @var array
     */
    public array $activePrograms = [];

    public array $dictionaryNames = [
        'SPECIALITY_TYPE',
        'FUNDING_SOURCE',
        'MR_BLANK_TYPES',
        'eHealth/clinical_impression_patient_categories',
    ];

    public function mount(LegalEntity $legalEntity): void
    {
        $this->getDictionary();

        $user = Auth::user();
        $roles = $user->allowedRoles;
        $mainSpeciality = $user->getMainSpeciality($legalEntity);
        $filteredPrograms = dictionary()->medicalPrograms()
            ->where('is_active', '=', true)
            ->where('type', '=', Type::MEDICATION);

        // Employee type filter
        $filteredPrograms = $filteredPrograms->filter(static function (array $program) use ($roles): bool {
            $allowedEmployeeTypes = Arr::get($program, 'medical_program_settings.employee_types_to_create_request', []);

            return empty($allowedEmployeeTypes) || $roles->intersect($allowedEmployeeTypes)->isNotEmpty();
        });

        // Main speciality filter, not applied when either speciality list is undefined
        if ($user->hasAllowedRole(Role::SPECIALIST) || $user->hasAllowedRole(Role::DOCTOR)) {
            $filteredPrograms = $filteredPrograms->filter(static function (array $program) use ($mainSpeciality): bool {
                $requestSpecialities = Arr::get($program, 'medical_program_settings.speciality_types_request_allowed');
                $carePlanSpecialities = Arr::get($program, 'medical_program_settings.speciality_types_care_plan_activity_allowed');

                if ($requestSpecialities === null || $carePlanSpecialities === null) {
                    return true;
                }

                return $mainSpeciality->intersect([...$requestSpecialities, ...$carePlanSpecialities])->isNotEmpty();
            });
        }

        $this->activePrograms = $filteredPrograms->values()->toArray();
    }

    public function render(): View
    {
        return view('livewire.dictionary.medication-program');
    }
}
