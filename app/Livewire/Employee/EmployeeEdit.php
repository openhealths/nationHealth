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
     * Loads the open draft, the request sent to eHealth without a synchronized decision or the position, and locks
     * the shown personal data. A new request replaces the whole position in eHealth, so it starts from the data
     * already sent, including the requested email. For a current owner, use the stored party data
     * and the account assigned to the position.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Employee  $employee
     * @return void
     */
    public function mount(LegalEntity $legalEntity, Employee $employee): void
    {
        $existingDraft = Repository::employee()->latestDraftForEmployee($employee);
        $sentRequest = $existingDraft ? null : Repository::employee()->latestSentRequestForEmployee($employee);

        $this->loadDictionaries();
        $this->employee = $employee;
        $this->employeeId = $employee->id;

        $this->loadDivisions($legalEntity);
        $this->applyImmutableFieldLocks();

        $positionName = $this->dictionaries['POSITION'][$employee->position] ?? $employee->position;
        $this->pageTitle = __('forms.edit_employee') . ' "' . $positionName . '" - ' . ($employee->party->fullName ?? '');

        $this->employeeRequestId = $existingDraft?->id;
        $this->employeeRequest = $existingDraft;
        $sourceRequest = $existingDraft ?? $sentRequest;
        $this->form->hydrate($sourceRequest ?? $employee);

        if ($existingDraft) {
            session()->flash('info', __('forms.draft_loaded_automatically'));
        }

        if ($sentRequest) {
            session()->flash('info', __('employees.sent_request_loaded'));
        }

        $requestEmail = $sourceRequest?->email ?? data_get($sourceRequest?->revision?->data, 'party.email');

        if ($sourceRequest && $employee->party->employees()->currentOwners($legalEntity->id)->exists()) {
            $this->form->restorePersonalData($employee->party);
            $requestEmail = null;
        }

        $this->lockPersonalData($requestEmail);
    }

    public function boot(): void
    {
        if ($this->employeeId) {
            $this->employee = Employee::findOrFail($this->employeeId);
        }
    }

    /**
     * Save the validated email and its matching account on the draft without changing the position's account.
     *
     * @return EmployeeRequest
     */
    protected function saveDraft(): EmployeeRequest
    {
        $preparedData = $this->form->getPreparedData();

        // Backend enforcement: immutable fields per 3.23.1.7
        if ($this->employee && $this->employee->id) {
            $preparedData['position'] = $this->employee->position;
            $preparedData['employee_type'] = $this->employee->employeeType;
            if ($this->employee->startDate) {
                $preparedData['start_date'] = toIsoDate($this->employee->startDate);
            }

            $preparedData['tax_id'] = $this->employee->party->taxId;
            $preparedData['no_tax_id'] = $this->employee->party->noTaxId;
            if ($this->employee->party->birthDate) {
                $preparedData['birth_date'] = toIsoDate($this->employee->party->birthDate);
            }

            $originalPrimarySpeciality = $this->employee->specialities()
                ->where('speciality_officio', true)
                ->first();

            if ($originalPrimarySpeciality) {
                $submittedSpecialities = $preparedData['doctor']['specialities'] ?? [];
                $filteredSpecialities = array_filter(
                    $submittedSpecialities,
                    fn ($spec) => empty($spec['speciality_officio'])
                );

                // getPreparedData() already returns snake_case — never reintroduce camelCase keys.
                $attestationDate = toIsoDate($originalPrimarySpeciality->attestationDate);
                $validToDate = toIsoDate($originalPrimarySpeciality->validToDate);

                $primarySpecData = array_filter([
                    'speciality' => $originalPrimarySpeciality->speciality,
                    'speciality_officio' => true,
                    'attestation_name' => $originalPrimarySpeciality->attestationName,
                    'attestation_date' => $attestationDate,
                    'certificate_number' => $originalPrimarySpeciality->certificateNumber,
                    'level' => $originalPrimarySpeciality->level,
                    'qualification_type' => $originalPrimarySpeciality->qualificationType,
                    'valid_to_date' => $validToDate,
                ], static fn ($value) => $value !== null && $value !== '');

                $submittedPrimary = Arr::first(
                    $submittedSpecialities,
                    fn (array $spec): bool => !empty($spec['speciality_officio'])
                        && ($spec['speciality'] ?? null) === $originalPrimarySpeciality->speciality
                );

                $filteredSpecialities[] = $submittedPrimary ?? $primarySpecData;
                $preparedData['doctor']['specialities'] = array_values($filteredSpecialities);
            }
        }

        $nestedDataForRevision = $this->mapRevisionData($preparedData);
        $nestedDataForRevision['employee_uuid'] = $this->employee->uuid;

        // Since we check for draft in mount(), $this->employeeRequestId is likely set if a draft existed.
        // We reuse the logic to update it.

        $employeeRequestData = Arr::only($preparedData, ['position', 'start_date', 'end_date', 'employee_type', 'division_id', 'email']);
        $employeeRequestData['user_id'] = filled($preparedData['email'] ?? null)
            ? Repository::user()->findByEmail($preparedData['email'])?->id
            : null;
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
