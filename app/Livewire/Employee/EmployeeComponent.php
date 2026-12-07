<?php

declare(strict_types=1);

namespace App\Livewire\Employee;

use App\Classes\eHealth\EHealth;
use App\Dto\Employee\Model as EmployeeData;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Enums\JobStatus;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\Status;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\User;
use App\Repositories\Repository;
use App\Traits\FormTrait;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use App\Livewire\Employee\Forms\EmployeeForm as Form;
use Log;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;
use Throwable;
use Illuminate\Validation\ValidationException;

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
     * Pending requests are synced before Get Employee details; importApprovedRequest() runs last.
     *
     * @param  Employee  $employee
     * @return bool Returns true on success, false on failure
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     */
    protected function syncEmployeeData(Employee $employee): bool
    {
        try {
            $token = session()->get(config('ehealth.api.oauth.bearer_token'));
            if (!$token) {
                throw new \RuntimeException('Сесія eHealth не активна. Будь ласка, перезайдіть.');
            }

            // 2. Close pending requests
            $this->syncPendingRequests($employee, $token);

            // 3. API Request
            $response = EHealth::employee()
                ->withToken($token)
                ->getDetails($employee->uuid, groupByEntities: true);

            $validatedData = $response->validate();

            DB::transaction(static function () use ($employee, $validatedData): void {
                Repository::employee()->updateEmployeeData(
                    $employee,
                    objectMapper()->map($validatedData['employee'], EmployeeData::class)
                );

                Repository::employee()->updateDetails(
                    $employee,
                    $validatedData['party'],
                    $validatedData['documents'],
                    $validatedData['phones'],
                    $validatedData['educations'] ?? null,
                    $validatedData['specialities'] ?? null,
                    $validatedData['qualifications'] ?? null,
                    $validatedData['scienceDegree'] ?? null
                );
            });

            // 4. Import the approved request
            $this->importApprovedRequest($employee->refresh(), $token);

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
     * Imports the APPROVED eHealth employee request of a position without a local one.
     *
     * Candidates: Get Employee Requests list by edrpou, status and no_tax_id with the party's first and last name.
     * Match: see approvedRequestCreatedPosition(); it works with and without the MIS token.
     * A stored request is relinked to the position and party; a missing one is created with its revision
     * and the local user with the request email.
     * eHealth and validation errors are logged; the synced position is kept.
     *
     * @param  Employee  $employee  Synced position.
     * @param  string  $token  User access token.
     */
    protected function importApprovedRequest(Employee $employee, string $token): void
    {
        $party = $employee->party;

        if (!$party
            || $party->users()->exists()
            || EmployeeRequest::whereEmployeeId($employee->id)->whereNotNull('email')->exists()) {
            return;
        }

        $legalEntity = $employee->legalEntity;
        $filters = [
            'edrpou' => $legalEntity->edrpou,
            'status' => RequestStatus::APPROVED->value,
            'no_tax_id' => $party->noTaxId ? 'true' : 'false',
        ];
        $page = 1;

        try {
            do {
                $response = EHealth::employeeRequest()->withToken($token)->getMany($filters, $page++);

                foreach ($response->validate() as $item) {
                    if ($item['status'] !== RequestStatus::APPROVED->value
                        || mb_strtolower($item['last_name']) !== mb_strtolower((string) $party->lastName)
                        || mb_strtolower($item['first_name']) !== mb_strtolower((string) $party->firstName)) {
                        continue;
                    }

                    $details = EHealth::employeeRequest()->withToken($token)->getDetails($item['uuid']);
                    $remote = $details->validate();

                    if (!$this->approvedRequestCreatedPosition($item['uuid'], $remote, $employee)) {
                        continue;
                    }

                    $local = EmployeeRequest::whereUuid($item['uuid'])->first();
                    if ($local) {
                        $local->update([
                            'employee_id' => $employee->id,
                            'party_id' => $party->id,
                            'email' => $local->email ?? $remote['email'],
                        ]);

                        return;
                    }

                    $employeeRequest = EmployeeRequest::create(
                        [
                            'employee_id' => $employee->id,
                            'sync_status' => JobStatus::COMPLETED->value,
                            'applied_at' => Carbon::parse($remote['updated_at'])->setTimezone(config('app.timezone')),
                        ] + $details->map($remote, $legalEntity, User::whereEmail($remote['email'])->value('id'), $party->id)
                    );

                    Repository::revision()->saveRevision($employeeRequest, [
                        'data' => EHealth::employeeRequest()->mapRevisionData($details),
                        'ehealth_response' => ['data' => $details->getData()],
                        'status' => RevisionStatus::APPLIED->value,
                    ]);

                    return;
                }
            } while ($response->isNotLast());
        } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException|RuntimeException|ValidationException $e) {
            Log::warning('[EmployeeSync] Approved employee request import failed', [
                'employee_id' => $employee->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Checks that an APPROVED employee request created the position.
     *
     * Primary check: employee_id from Get Employee ID by Employee Request ID with the MIS token.
     * Fallback when the MIS token is missing, expired or rejected, or its response is invalid:
     * the request details are compared with the position by Repository::employee()->requestDetailsMatchEmployee().
     *
     * @param  string  $requestUuid  Employee request id in eHealth.
     * @param  array<string, mixed>  $details  Validated Get Employee Request by ID data.
     * @param  Employee  $employee  Synced position.
     * @return bool
     */
    protected function approvedRequestCreatedPosition(string $requestUuid, array $details, Employee $employee): bool
    {
        try {
            $link = EHealth::employeeRequest()->getEmployeeIdWithMisToken($requestUuid)->validate();

            return $link['status'] === RequestStatus::APPROVED->value
                && strtolower((string) ($link['employee_id'] ?? '')) === strtolower($employee->uuid);
        } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException|RuntimeException|ValidationException $e) {
            Log::warning('[EmployeeSync] Employee id lookup with the MIS token failed, request details are compared', [
                'employee_request_uuid' => $requestUuid,
                'error' => $e->getMessage(),
            ]);

            return Repository::employee()->requestDetailsMatchEmployee($details, $employee);
        }
    }

    /**
     * Checks hanging requests (NEW with uuid, or legacy SIGNED) for this employee in eHealth.
     * If the request in eHealth is already APPROVED/REJECTED/EXPIRED, updates the local status.
     */
    protected function syncPendingRequests(Employee $employee, string $token): void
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
