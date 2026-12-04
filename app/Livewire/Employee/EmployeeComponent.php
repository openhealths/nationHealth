<?php

declare(strict_types=1);

namespace App\Livewire\Employee;

use App\Classes\eHealth\EHealth;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\Status;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Repositories\Repository;
use App\Traits\FormTrait;
use Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use App\Livewire\Employee\Forms\EmployeeForm as Form;
use Log;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

abstract class EmployeeComponent extends Component
{
    use FormTrait;

    public Form $form;
    #[Locked]
    public bool $isPersonalDataLocked = false;

    /** Locked personal data still allows entering an e-mail missing from the party users and requests. */
    #[Locked]
    public bool $canEnterEmail = false;

    /** E-mail shown in the disabled field of locked personal data, restored instead of the submitted one. */
    #[Locked]
    public ?string $lockedEmail = null;

    /** Personal data and documents of an open draft shown in the disabled fields, restored instead of the submitted ones. */
    #[Locked]
    public array $lockedPersonalData = [];
    public bool $isPositionDataLocked = false;

    // Locks only IMMUTABLE fields (Position, Type, StartDate)
    // Allows editing: Division
    public bool $isCorePositionDataLocked = false;
    #[Locked]
    public ?int $employeeRequestId = null;
    public array $divisions = [];
    public bool $showSignatureModal = false;
    public bool $showRequestPreviewModal = false;

    #[Locked]
    public ?array $dictionaryNames = [
        'PHONE_TYPE', 'COUNTRY', 'SETTLEMENT_TYPE', 'SPECIALITY_TYPE', 'DIVISION_TYPE',
        'SPECIALITY_LEVEL', 'GENDER', 'QUALIFICATION_TYPE', 'SCIENCE_DEGREE', 'DOCUMENT_TYPE',
        'SPEC_QUALIFICATION_TYPE', 'EMPLOYEE_TYPE', 'POSITION', 'EDUCATION_DEGREE'
    ];

    #[Locked]
    public ?array $dictionaries = [];

    /**
     * This is the single, public method that child components will call.
     */
    public function loadDictionaries(): void
    {
        $this->getDictionary();
    }

    /**
     * The protected getDictionary method contains the implementation.
     */
    protected function getDictionary(): void
    {
        $catalogue = dictionary()->basics();
        $this->dictionaries = [];
        $missingDictionaries = false;
        foreach ($this->dictionaryNames ?? [] as $name) {
            $this->dictionaries[$name] = $this->form->activeOptions($name);
            $missingDictionaries = $missingDictionaries || !$catalogue->contains('name', $name);
        }

        $labelNames = array_intersect(
            array_merge(array_keys(Form::ROLE_DICTIONARIES), ['SCIENCE_DEGREE']),
            $catalogue->pluck('name')->all()
        );
        $this->dictionaries = array_replace(
            $this->dictionaries,
            $catalogue->getMultipleFormatted($labelNames, onlyActive: false)->toArray()
        );
        $this->dictionaries['EMPLOYEE_TYPE'] = $this->form->employeeTypes();
        $this->filterEmployeeDocumentTypes();

        if ($missingDictionaries) {
            session()->flash('error', __('employees.dictionaries_unavailable'));
        }
    }

    #[Computed]
    public function employeeTypePosition(): array
    {
        return $this->form->optionsByEmployeeType('POSITION');
    }

    #[Computed]
    public function employeeTypeSpecialities(): array
    {
        return $this->form->optionsByEmployeeType('SPECIALITY_TYPE');
    }

    #[Computed]
    public function employeeTypeLevels(): array
    {
        return $this->form->optionsByEmployeeType('SPECIALITY_LEVEL');
    }

    #[Computed]
    public function employeeTypeDegrees(): array
    {
        return $this->form->optionsByEmployeeType('EDUCATION_DEGREE');
    }

    #[Computed]
    public function employeeTypeQualifications(): array
    {
        return $this->form->optionsByEmployeeType('QUALIFICATION_TYPE');
    }

    #[Computed]
    public function employeeTypeSpecQualifications(): array
    {
        return $this->form->optionsByEmployeeType('SPEC_QUALIFICATION_TYPE');
    }

    #[Computed]
    public function activeSpecialities(): array
    {
        return $this->form->activeOptions('SPECIALITY_TYPE');
    }

    #[Computed]
    public function activeSpecialityLevels(): array
    {
        return $this->form->activeOptions('SPECIALITY_LEVEL');
    }

    #[Computed]
    public function activeSpecQualifications(): array
    {
        return $this->form->activeOptions('SPEC_QUALIFICATION_TYPE');
    }

    #[Computed]
    public function scienceDegreeOptions(): array
    {
        return $this->form->activeOptions('SCIENCE_DEGREE');
    }

    /**
     * Employee request accepts only EMPLOYEE_IDENTITY_DOCUMENT_TYPES (eHealth chart parameter).
     *
     * @see https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/17570365551/DRAFT+REST+API+Create+Employee+Request+v2+API-005-024-0001
     */
    protected function filterEmployeeDocumentTypes(): void
    {
        $allowedTypes = config('ehealth.employee_identity_document_types', []);

        $this->dictionaries['DOCUMENT_TYPE'] = array_intersect_key(
            $this->dictionaries['DOCUMENT_TYPE'] ?? [],
            array_flip($allowedTypes)
        );
    }

    /**
     * Warns when the stored identity documents lack required details (TV 3.23.1.2.3).
     *
     * Documents are read-only on position pages: a current owner completes them in legal entity editing,
     * other employees in personal data editing.
     *
     * @param  Party  $party  Party whose documents are shown.
     * @param  int  $legalEntityId  Current legal entity.
     * @return void
     */
    protected function warnAboutIncompleteDocuments(Party $party, int $legalEntityId): void
    {
        if (!$this->form->hasIncompleteDocuments()) {
            return;
        }

        session()->flash('warning', $party->employees()->currentOwners($legalEntityId)->exists()
            ? __('employees.documents.complete_in_legal_entity')
            : __('employees.documents.complete_in_personal_data'));
    }

    /**
     * Dictionary label for a stored position code. Free text is shown as entered.
     */
    public function positionDisplayLabel(): string
    {
        $code = (string) $this->form->position;

        if ($code === '') {
            return '';
        }

        return $this->dictionaries['POSITION'][$code] ?? $code;
    }

    public function updatedFormEmployeeType(): void
    {
        if ($this->isPositionDataLocked || $this->isCorePositionDataLocked) {
            return;
        }

        $this->form->position = '';
        $this->form->positionIsCustom = false;
    }

    public function updatedFormPositionIsCustom(): void
    {
        if ($this->isPositionDataLocked || $this->isCorePositionDataLocked) {
            return;
        }

        $this->form->position = '';
    }

    #[Computed]
    public function employeeFullName(): string
    {
        if (isset($this->employee) && $this->employee->party) {
            return $this->employee->party->fullName;
        }

        if (isset($this->party)) {
            return $this->party->fullName;
        }

        if (!empty($this->form->party['lastName'])) {
            return trim($this->form->party['lastName'] . ' ' . $this->form->party['firstName']);
        }

        return '';
    }

    protected function loadDivisions(LegalEntity $legalEntity): void
    {
        $this->divisions = $legalEntity->divisions()->where('status', Status::ACTIVE)->get(['id', 'name'])->toArray();
    }

    /**
     * Core logic to synchronize a single employee with eHealth.
     * This method is shared between Index and Show components.
     *
     * @param  Employee  $employee
     * @return bool Returns true on success, false on failure
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     */
    protected function syncEmployeeData(Employee $employee): bool
    {
        // 1. Validation
        if (Gate::denies('syncEmployee', $employee)) {
            $this->dispatch('flashMessage', [
                'message' => 'Синхронізація недоступна для цього працівника.',
                'type' => 'error'
            ]);

            return false;
        }

        try {
            $token = session()->get(config('ehealth.api.oauth.bearer_token'));
            if (!$token) {
                throw new \RuntimeException('Сесія eHealth не активна. Будь ласка, перезайдіть.');
            }

            // 2. API Request
            $response = EHealth::employee()
                ->withToken($token)
                ->getDetails($employee->uuid, groupByEntities: true);

            $validatedData = $response->validate();

            // The grouped details carry the selected position's status and end date separately from its party data.
            Repository::employee()->updateDetails(
                $employee,
                $validatedData['party'],
                $validatedData['documents'],
                $validatedData['phones'],
                $validatedData['educations'] ?? null,
                $validatedData['specialities'] ?? null,
                $validatedData['qualifications'] ?? null,
                $validatedData['scienceDegree'] ?? null,
                employment: $validatedData['employee']
            );

            // 4. Close/Actualize Pending Requests
            $this->actualizePendingRequests($employee, $token);

            $this->dispatch('flashMessage', [
                'message' => 'Дані працівника успішно оновлено з ЕСОЗ',
                'type' => 'success'
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Single Employee Sync Failed', [
                'employee_id' => $employee->id,
                'error' => $e->getMessage()
            ]);

            $this->dispatch('flashMessage', [
                'message' => 'Помилка синхронізації: ' . $e->getMessage(),
                'type' => 'error'
            ]);

            return false;
        }
    }

    /**
     * Checks hanging requests (NEW with uuid, or legacy SIGNED) for this employee in eHealth.
     * If the request in eHealth is already APPROVED/REJECTED, updates the local status.
     *
     * @param  Employee  $employee
     * @param  string  $token
     * @return void
     */
    protected function actualizePendingRequests(Employee $employee, string $token): void
    {
        $pendingRequests = EmployeeRequest::query()
            ->where('employee_id', $employee->id)
            ->pendingEhealth()
            ->get();

        if ($pendingRequests->isEmpty()) {
            return;
        }

        foreach ($pendingRequests as $request) {
            try {
                // Fetch specific request status from eHealth by UUID
                $response = EHealth::employeeRequest()
                    ->withToken($token)
                    ->getMany(['id' => $request->uuid]);

                $data = $response->validate();
                $remoteRequestData = $data[0] ?? null;

                if (!$remoteRequestData) {
                    continue;
                }

                $remoteStatus = $remoteRequestData['status'] ?? null;

                // Update local status based on remote status
                if ($remoteStatus === 'APPROVED') {
                    $request->update(
                        [
                            'status' => RequestStatus::APPROVED,
                            'applied_at' => now(),
                        ]
                    );
                    $request->revision?->update(['status' => RevisionStatus::APPLIED]);

                } elseif (in_array($remoteStatus, ['REJECTED', 'EXPIRED'])) {
                    $newStatus = ($remoteStatus === 'REJECTED') ? RequestStatus::REJECTED : RequestStatus::EXPIRED;
                    $request->update(
                        [
                            'status' => $newStatus,
                            'applied_at' => now(),
                        ]
                    );
                }

            } catch (\Exception $e) {
                Log::warning("Failed to check status for request {$request->uuid}: " . $e->getMessage());
                // Continue to next request without stopping the flow
            }
        }
    }

    #[Computed]
    public function canEnableNoTaxId(): bool
    {
        return array_any(
            $this->form->documents,
            fn ($document) => !empty($document['number']) && in_array(
                $document['type'] ?? null,
                config('ehealth.no_tax_id_document_types', []),
                true
            )
        );
    }

    public function updatedFormDocuments(): void
    {
        unset($this->canEnableNoTaxId);

        $this->syncTaxIdFromDocument();

        if (($this->form->party['noTaxId'] ?? false) && $this->canEnableNoTaxId) {
            $this->resetValidation('form.party.taxId');
        }
    }

    /**
     * Handles the click event on the "no tax ID" checkbox.
     */
    public function toggleNoTaxId(): void
    {
        if ($this->canEnableNoTaxId) {
            $this->form->party['noTaxId'] = !$this->form->party['noTaxId'];
            $this->syncTaxIdFromDocument();
        } else {
            $this->flashError(__('forms.no_tax_id_document_required'));
            $this->dispatch('scroll-to-element', selector: '#section-documents');
            $this->dispatch('highlight-section', selector: '#section-documents');
        }
    }

    /**
     * Syncs the Tax ID field with the number from a suitable document.
     */
    public function syncTaxIdFromDocument(): void
    {
        if (($this->form->party['noTaxId'] ?? false) === false) {
            return;
        }

        foreach ($this->form->documents as $document) {
            if (!empty($document['number']) && in_array($document['type'] ?? null, config('ehealth.no_tax_id_document_types', []), true)) {
                $this->form->party['taxId'] = $document['number'];

                return;
            }
        }
    }

    protected function flashError(string $message): void
    {
        session()->flash('error', $message);
        $this->dispatch('flashMessage', ['message' => $message, 'type' => 'error']);
    }
}
