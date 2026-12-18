<?php

declare(strict_types=1);

namespace App\Livewire\Employee\Forms;

use App\Enums\Status;
use App\Enums\User\Role;
use App\Models\Employee\Employee;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Form;

class EmployeeDeactivationForm extends Form
{
    /**
     * ID of the employee being deactivated.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $employeeId = null;

    #[Locked]
    public string $employeeName = '';

    #[Locked]
    public bool $isDoctor = false;

    /**
     * Start date of the position in the Y-m-d format, the earliest allowed end date.
     *
     * @var string
     */
    #[Locked]
    public string $startDate = '';

    public string $status = Status::STOPPED->value;

    /**
     * End date of the position in the app date format shown by the datepicker.
     *
     * @var string
     */
    public string $endDate = '';

    /**
     * Fill the form for the given employee. The end date defaults to today, or to the position start when it is later.
     *
     * @param  Employee  $employee
     * @return void
     */
    public function fillFromEmployee(Employee $employee): void
    {
        $this->reset();

        $today = now()->toDateString();

        $this->employeeId = $employee->id;
        $this->employeeName = $employee->fullName;
        $this->isDoctor = $employee->employeeType === Role::DOCTOR->value;
        $this->startDate = toIsoDate($employee->startDate) ?? '';
        $this->endDate = formatDisplayDate($this->startDate > $today ? $this->startDate : $today);
    }

    /**
     * Rules for deactivating an employee: STOPPED needs an end date between the position start and today,
     * ENTERED_IN_ERROR has no end date.
     *
     * @return array
     */
    protected function rules(): array
    {
        return [
            'status' => ['required', Rule::in([Status::STOPPED->value, Status::ENTERED_IN_ERROR->value])],
            'endDate' => [
                'exclude_unless:status,' . Status::STOPPED->value,
                'required',
                'date',
                'before_or_equal:today',
                Rule::when($this->startDate !== '', 'after_or_equal:' . $this->startDate),
            ],
        ];
    }

    /**
     * Messages of the end date bounds.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'endDate.before_or_equal' => __('employees.deactivation_end_date_in_future'),
            'endDate.after_or_equal' => __('employees.deactivation_end_date_before_start'),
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
            'status' => __('forms.status.label'),
            'endDate' => __('forms.end_date'),
        ];
    }
}
