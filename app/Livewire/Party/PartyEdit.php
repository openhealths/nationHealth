<?php

declare(strict_types=1);

namespace App\Livewire\Party;

use AllowDynamicProperties;
use App\Livewire\Employee\AbstractEmployeeFormManager;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Repositories\Repository;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

#[AllowDynamicProperties]
class PartyEdit extends AbstractEmployeeFormManager
{
    #[Locked]
    public ?int $partyId = null;

    #[Locked]
    public ?int $partyEmployeeId = null;

    protected ?Party $party = null;

    public function mount(LegalEntity $legalEntity, Party $party): void
    {
        $this->loadDictionaries();
        $this->loadDivisions($legalEntity);
        $this->party = $party;
        $this->partyId = $party->id;
        $this->pageTitle = __('forms.edit_personal_data') . ' - ' . ($party->fullName ?? '');

        $employee = $party->employees()->registeredActive($legalEntity->id)
            ->latest('start_date')
            ->latest('id')
            ->firstOrFail();
        $this->partyEmployeeId = $employee->id;

        $existingDraft = Repository::employee()->latestDraftForEmployee($employee);
        $this->employeeRequestId = $existingDraft?->id;
        $this->employeeRequest = $existingDraft;
        $this->form->hydrate($existingDraft ?? $employee);

        if ($existingDraft) {
            session()->flash('info', __('forms.draft_loaded_automatically'));
        }

        $this->isPartyDataPartiallyLocked = true;
        $this->isPositionDataLocked = true;
    }

    public function boot(): void
    {
        if ($this->partyId) {
            $legalEntityId = legalEntity()->id;
            $this->party = Party::query()
                ->whereHas('employees', fn ($employees) => $employees->filterByLegalEntityId($legalEntityId))
                ->findOrFail($this->partyId);
        }
    }

    #[Computed]
    public function partyPositions(): Collection
    {
        // Filter employees to show only positions within the current Legal Entity
        return $this->party->employees()
            ->where('legal_entity_id', legalEntity()->id)
            ->with('division')
            ->get();
    }

    /**
     * Restores the stored birth date before validating document issuance dates.
     */
    protected function restoreLockedPersonalData(): void
    {
        parent::restoreLockedPersonalData();
        $this->form->party['birthDate'] = convertToAppDateFormat($this->party->birthDate);
    }

    /**
     * Creates a draft that contains updated personal data (Party/Documents)
     * AND unchanged position data (from blocked fields).
     */
    protected function handleDraftPersistence(): EmployeeRequest
    {
        $employee = $this->party->employees()->registeredActive(legalEntity()->id)->find($this->partyEmployeeId);
        if (!$employee instanceof Employee) {
            throw ValidationException::withMessages([
                'form.documents' => __('employees.documents.position_unavailable'),
            ]);
        }

        $this->employee = $employee;
        $preparedData = $this->form->getPreparedData();
        $nestedDataForRevision = $this->mapRevisionData($preparedData);
        $nestedDataForRevision['employee_uuid'] = $employee->uuid;

        // Data for Request Model (System fields)
        // Since PartyEdit view blocks position fields, preparedData has them from hydrate (which got them from Draft or Employee)
        $employeeRequestData = [
            'user_id' => $employee->user_id,
            'party_id' => $this->party->id,
            'employee_id' => $employee->id,
            'position' => $preparedData['position'] ?? $employee->position, // Use form data if present (from merged draft)
            'employee_type' => $preparedData['employee_type'] ?? $employee->employee_type,
            'start_date' => $preparedData['start_date'] ?? $employee->start_date?->format('Y-m-d'),
            'division_id' => $preparedData['division_id'] ?? $employee->division_id,
            'email' => $preparedData['email']
        ];

        if ($this->employeeRequestId) {
            $existingRequest = EmployeeRequest::query()
                ->filterByLegalEntityId(legalEntity()->id)
                ->where('employee_id', $employee->id)
                ->whereNull('uuid')
                ->whereNull('applied_at')
                ->with('revision')
                ->find($this->employeeRequestId);
            if ($existingRequest && Repository::employee()->requestMatchesEmployee($existingRequest, $employee)) {
                $existingRequest->fill($employeeRequestData)->save();
                $existingRequest->revision?->update(['data' => $nestedDataForRevision]);

                return $existingRequest;
            }
        }

        $newRequest = Repository::employee()->createEmployeeRequestDraft($employeeRequestData, legalEntity(), $employee);
        $this->saveRevisionForRequest($newRequest, $nestedDataForRevision);

        return $newRequest;
    }

    public function render(): View
    {
        return view('livewire.party.party-edit')->with('pageTitle', $this->pageTitle);
    }
}
