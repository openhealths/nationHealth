<?php

declare(strict_types=1);

namespace App\Livewire\Employee;

use AllowDynamicProperties;
use App\Core\Arr;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use Illuminate\View\View;
use Livewire\Attributes\Locked;

#[AllowDynamicProperties]
class EmployeeEdit extends AbstractEmployeeFormManager
{
    #[Locked]
    public ?int $employeeId = null;

    /**
     * Loads the position or its open draft and locks the shown personal data. A draft of a current owner
     * shows the stored party data.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Employee  $employee
     * @return void
     */
    public function mount(LegalEntity $legalEntity, Employee $employee): void
    {
        $existingDraft = Repository::employee()->latestDraftForEmployee($employee);

        $this->loadDictionaries();
        $this->employee = $employee;
        $this->employeeId = $employee->id;

        $this->loadDivisions($legalEntity);
        $this->applyImmutableFieldLocks();

        $positionName = $this->dictionaries['POSITION'][$employee->position] ?? $employee->position;
        $this->pageTitle = __('forms.edit_employee') . ' "' . $positionName . '" - ' . ($employee->party->fullName ?? '');

        $this->employeeRequestId = $existingDraft?->id;
        $this->employeeRequest = $existingDraft;
        $this->form->hydrate($existingDraft ?? $employee);

        if ($existingDraft) {
            session()->flash('info', __('forms.draft_loaded_automatically'));
        }

        if ($existingDraft && $employee->party->employees()->currentOwners($legalEntity->id)->exists()) {
            $this->form->restorePersonalData($employee->party);
        }

        $this->lockPersonalData();
    }

    public function boot(): void
    {
        if ($this->employeeId) {
            $this->employee = Employee::findOrFail($this->employeeId);
        }
    }

    protected function handleDraftPersistence(): EmployeeRequest
    {
        $preparedData = $this->form->getPreparedData();
        $nestedDataForRevision = $this->mapRevisionData($preparedData);
        $nestedDataForRevision['employee_uuid'] = $this->employee->uuid;

        // Since we check for draft in mount(), $this->employeeRequestId is likely set if a draft existed.
        // We reuse the logic to update it.

        $employeeRequestData = Arr::only($preparedData, ['position', 'start_date', 'end_date', 'employee_type', 'division_id', 'email']);
        $employeeRequestData['user_id'] = $this->employee->party?->users()->first()?->id;
        $employeeRequestData['party_id'] = $this->employee->party->id;
        $employeeRequestData['employee_id'] = $this->employee->id;

        if ($this->employeeRequestId) {
            $existingRequest = EmployeeRequest::find($this->employeeRequestId);

            if ($existingRequest && is_null($existingRequest->uuid)) {
                $existingRequest->fill($employeeRequestData)->save();

                // Merge revision data carefully (though mapRevisionData usually has everything needed from form)
                // Since form was hydrated from draft, getPreparedData contains previous draft values + new edits.
                $existingRequest->revision?->update(['data' => $nestedDataForRevision]);

                return $existingRequest;
            }
        }

        // Create new if really nothing exists
        $newRequest = Repository::employee()->createEmployeeRequestDraft(
            $employeeRequestData,
            legalEntity(),
            $this->employee
        );

        $this->saveRevisionForRequest($newRequest, $nestedDataForRevision);

        return $newRequest;
    }

    /**
     * The render method. It doesn't need to pass any data, because the template
     * is already bound to the component's public properties (like $this->form).
     */
    public function render(): View
    {
        return view('livewire.employee.employee-edit')->with('pageTitle', $this->pageTitle);
    }
}
