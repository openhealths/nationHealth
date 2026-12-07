<?php

declare(strict_types=1);

namespace App\Livewire\EmployeeRole;

use App\Classes\eHealth\EHealth;
use App\Dto\EmployeeRole\Ehealth as EhealthData;
use App\Dto\EmployeeRole\Model as EmployeeRoleData;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\EmployeeRole\Forms\EmployeeRoleForm as Form;
use App\Models\Employee\Employee;
use App\Models\EmployeeRole;
use App\Models\HealthcareService;
use App\Repositories\Repository;
use App\Traits\FormTrait;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Throwable;

class EmployeeRoleCreate extends Component
{
    use FormTrait;

    public Form $form;

    public array $dictionaryNames = ['POSITION', 'SPECIALITY_TYPE'];

    public function mount(): void
    {
        $this->getDictionary();
    }

    /**
     * Active employees of the legal entity for whom a role can be created.
     *
     * @return array
     */
    #[Computed]
    public function employees(): array
    {
        return Employee::activeSpecialists(legalEntity()->id)
            ->get()
            ->map(fn(Employee $employee): array => [
                'uuid' => $employee->uuid,
                'label' => $employee->fullName . ' - ' . ($this->dictionaries['POSITION'][$employee->position] ?? ''),
            ])
            ->toArray();
    }

    /**
     * Active healthcare services of the legal entity for which a role can be created.
     *
     * @return array
     */
    #[Computed]
    public function healthcareServices(): array
    {
        return HealthcareService::active()
            ->get()
            ->map(function (HealthcareService $healthcareService): array {
                $specialityPrefix = $healthcareService->specialityType
                    ? ($this->dictionaries['SPECIALITY_TYPE'][$healthcareService->specialityType] ?? '') . ' - '
                    : '';

                return [
                    'uuid' => $healthcareService->uuid,
                    'label' => $specialityPrefix . $healthcareService->division->name,
                ];
            })
            ->toArray();
    }

    public function create(): void
    {
        if (Auth::user()->cannot('create', EmployeeRole::class)) {
            Session::flash('error', __('employee-roles.policy.create'));

            return;
        }

        try {
            $this->form->validate();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        try {
            $response = EHealth::employeeRole()->create(
                objectMapper()->map($this->form, EhealthData::class)->toArray(),
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when creating an employee role');

            return;
        }

        try {
            Repository::employeeRole()->store(objectMapper()->map($response->validate(), EmployeeRoleData::class));

            Session::flash('success', __('employee-roles.success.created'));
            $this->redirectRoute('employee-role.index', [legalEntity()], navigate: true);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store employee role');

            return;
        }
    }

    public function render(): View
    {
        return view('livewire.employee-role.employee-role-create');
    }
}
