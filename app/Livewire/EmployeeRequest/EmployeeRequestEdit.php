<?php

declare(strict_types=1);

namespace App\Livewire\EmployeeRequest;

use AllowDynamicProperties;
use App\Core\Arr;
use App\Livewire\Employee\AbstractEmployeeFormManager;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use Illuminate\View\View;
use Illuminate\Validation\ValidationException;

#[AllowDynamicProperties]
class EmployeeRequestEdit extends AbstractEmployeeFormManager
{
    /**
     * Loads the request into the form. Personal data is locked and restored from the party
     * when updatePersonalData is denied.
     */
    public function mount(LegalEntity $legalEntity, EmployeeRequest $employee_request): void
    {
        $this->employeeRequest = $employee_request;
        $this->employeeRequestId = $employee_request->id;

        if ($this->redirectIfEmployeeRequestAlreadyProcessed()) {
            return;
        }

        $this->loadDictionaries();
        $this->loadDivisions($legalEntity);

        $employeeName = $employee_request->party->fullName ?? ($employee_request->employee->party->fullName ?? '');
        $positionName = $this->dictionaries['POSITION'][$employee_request->position] ?? $employee_request->position;
        $this->pageTitle = __('forms.edit_employee_request') . ' "' . $positionName . '" - ' . $employeeName;

        $this->form->hydrate($this->employeeRequest);

        // LOCK LOGIC:
        if (!is_null($employee_request->uuid)) {
            // Signed Request: Lock Position fully
            $this->isPositionDataLocked = true;
            session()?->flash('info', __('forms.signed_request_can_edit_party_only'));
        } else {
            // Draft: Allow editing mutable fields, but LOCK immutable ones if linked to Employee
            $this->isPositionDataLocked = false;
            $this->isPersonalDataLocked = false;

            // This sets isCorePositionDataLocked = true AND isPartyDataPartiallyLocked = true
            // IF employee_id is present.
            $this->applyImmutableFieldLocks();
        }

        $party = $employee_request->party ?? $employee_request->employee?->party;

        if ($party && $party->employees()->currentOwners($legalEntity->id)->exists()) {
            $this->form->restorePersonalData($party);
            $this->lockPersonalData();
        }
    }

    public function boot(): void
    {
        if ($this->employeeRequestId) {
            $this->employeeRequest = EmployeeRequest::findOrFail($this->employeeRequestId);
            $this->redirectIfEmployeeRequestAlreadyProcessed();
        }
    }

    /**
     * Save the account matching the draft email and its party for an ordinary creation draft.
     * Clear missing links and keep the original party for existing and additional positions.
     * Preserve the position's account when personal data is locked.
     *
     * @return EmployeeRequest
     * @throws ValidationException
     */
    protected function saveDraft(): EmployeeRequest
    {
        $employee = Repository::employee()->employeeForRequest($this->employeeRequest);

        if ($this->employeeRequest->employeeId && !$employee) {
            throw ValidationException::withMessages(['employeeRequestId' => __('employees.request_employee_mismatch')]);
        }

        $isAdditionalPosition = !$this->employeeRequest->employeeId
            && $this->employeeRequest->partyId
            && Repository::employee()->hasPartyInLegalEntity($this->employeeRequest->partyId, legalEntity()->id);

        $selectedUser = $isAdditionalPosition ? $this->resolvePositionEmailUser($this->employeeRequest->party) : null;
        $preparedData = $this->form->getPreparedData();

        if ($this->isPersonalDataLocked && $employee?->user) {
            $preparedData['email'] = $employee->user->email;

            $selectedUser = $employee->user;
        } elseif (!$isAdditionalPosition && filled($preparedData['email'] ?? null)) {
            $selectedUser = Repository::user()->findByEmail($preparedData['email']);
        }

        $nestedDataForRevision = $this->mapRevisionData($preparedData);

        // ---Ensure employee_uuid is present if linked to an employee ---
        if ($employee) {
            $nestedDataForRevision['employee_uuid'] = $employee->uuid;
        }

        // If it's a SIGNED request being corrected -> Create NEW Draft (Standard logic)
        if (!is_null($this->employeeRequest->uuid)) {
            $employeeRequestData = Arr::only($preparedData, ['position', 'start_date', 'end_date', 'employee_type', 'division_id', 'email']);
            $employeeRequestData['user_id'] = $selectedUser?->id;
            $employeeRequestData['party_id'] = $employee || $isAdditionalPosition
                ? $this->employeeRequest->partyId
                : $selectedUser?->partyId;
            $employeeRequestData['employee_id'] = $this->employeeRequest->employee_id;

            $newRequest = Repository::employee()->createEmployeeRequestDraft(
                $employeeRequestData,
                legalEntity(),
                $employee
            );

            $this->saveRevisionForRequest($newRequest, $nestedDataForRevision);
            $this->employeeRequestId = $newRequest->id;

            return $newRequest;
        }

        // If it's a DRAFT -> Update existing
        $requestAttributes = Arr::only($preparedData, ['position', 'employee_type', 'start_date', 'end_date', 'division_id', 'email']);
        $requestAttributes['user_id'] = $selectedUser?->id;
        if (!$employee && !$isAdditionalPosition) {
            $requestAttributes['party_id'] = $selectedUser?->partyId;
        }

        $this->employeeRequest->fill($requestAttributes)->save();

        if ($this->employeeRequest->revision) {
            $this->employeeRequest->revision->update(['data' => $nestedDataForRevision]);
        } else {
            $this->saveRevisionForRequest($this->employeeRequest, $nestedDataForRevision);
        }

        return $this->employeeRequest;
    }

    public function render(): View
    {
        return view('livewire.employee.employee-edit')->with('pageTitle', $this->pageTitle);
    }
}
