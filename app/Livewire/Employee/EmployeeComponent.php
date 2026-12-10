<?php

declare(strict_types=1);

namespace App\Livewire\Employee;

use App\Classes\eHealth\EHealth;
use App\Dto\Employee\Model as EmployeeData;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Enums\Party\VerificationStatus;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Livewire\Actions\Logout;
use App\Models\LegalEntity;
use App\Models\Role as ModelsRole;
use App\Models\User;
use App\Repositories\Repository;
use App\Traits\FormTrait;
use Collator;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use App\Livewire\Employee\Forms\EmployeeForm as Form;
use Log;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

abstract class EmployeeComponent extends Component
{
    use FormTrait;

    /**
     * Dictionaries loaded with inactive values to label stored codes besides the role dictionaries.
     */
    public const array LABEL_DICTIONARIES = ['SCIENCE_DEGREE', VerificationStatus::DICTIONARY];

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

    public bool $showDeactivateModal = false;
    public ?int $employeeIdToDeactivate = null;
    public ?string $employeeToDeactivateName = null;
    public bool $isDoctorToDeactivate = false;
    public string $deactivationEndDate = '';
    public string $deactivationStatus = Status::STOPPED->value;

    /** Start date of the position to deactivate, the earliest allowed end date in the Y-m-d format. */
    public string $deactivationEarliestEndDate = '';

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
            array_merge(array_keys(Form::ROLE_DICTIONARIES), self::LABEL_DICTIONARIES),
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

    /**
     * Positions allowed for each employee type, sorted by their Ukrainian names.
     *
     * @return array<string, array<string, string>>
     */
    #[Computed]
    public function employeeTypePosition(): array
    {
        $collator = new Collator('uk_UA');

        return array_map(static function (array $positions) use ($collator): array {
            uasort($positions, static fn ($left, $right): int => $collator->compare((string) $left, (string) $right));

            return $positions;
        }, $this->form->optionsByEmployeeType('POSITION'));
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

    /**
     * Load active divisions; a name shared by several divisions is labelled with the division address.
     *
     * @param  LegalEntity  $legalEntity
     * @return void
     */
    protected function loadDivisions(LegalEntity $legalEntity): void
    {
        $divisions = $legalEntity->divisions()->where('status', Status::ACTIVE)->with('addresses')->get(['id', 'name']);
        $nameCounts = $divisions->countBy('name');

        $this->divisions = $divisions->map(static function ($division) use ($nameCounts): array {
            $address = $division->addresses->first();
            $addressLine = $address
                ? trim(implode(', ', array_filter([$address->settlement, trim($address->street . ' ' . $address->building)])))
                : '';

            return [
                'id' => $division->id,
                'name' => $division->name,
                'label' => $nameCounts[$division->name] > 1 && $addressLine !== ''
                    ? $division->name . ' (' . $addressLine . ')'
                    : $division->name,
            ];
        })->all();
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
        try {
            $token = session()->get(config('ehealth.api.oauth.bearer_token'));
            if (!$token) {
                throw new RuntimeException(__('employees.sync.session_inactive'));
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

            $employee->setSyncStatus(JobStatus::COMPLETED);

            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.employee_updated'),
                'type' => 'success'
            ]);

            return true;

        } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException $e) {
            Log::error('Single Employee Sync Failed: eHealth request', [
                'employee_id' => $employee->id,
                'error' => $e->getMessage()
            ]);

            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.ehealth_error', ['error' => $e->getMessage()]),
                'type' => 'error'
            ]);

            return false;
        } catch (Exception $e) {
            Log::error('Single Employee Sync Failed', [
                'employee_id' => $employee->id,
                'error' => $e->getMessage()
            ]);

            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.employee_error', ['error' => $e->getMessage()]),
                'type' => 'error'
            ]);

            return false;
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

            } catch (Exception $e) {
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

    /**
     * Non-blocking warning for an RNOKPP whose check digit fails or whose first five digits
     * do not encode the entered birth date (days since 31.12.1899).
     *
     * @return string|null
     */
    #[Computed]
    public function taxIdWarning(): ?string
    {
        $taxId = (string) ($this->form->party['taxId'] ?? '');

        if (($this->form->party['noTaxId'] ?? false) || preg_match('/^\d{10}$/', $taxId) !== 1) {
            return null;
        }

        $digits = array_map('intval', str_split($taxId));
        $sum = 0;

        foreach ([-1, 5, 7, 9, 4, 6, 10, 5, 7] as $index => $weight) {
            $sum += $digits[$index] * $weight;
        }

        if (((($sum % 11) + 11) % 11) % 10 !== $digits[9]) {
            return __('employees.tax_id_checksum_warning');
        }

        $birthDate = $this->parseFlexibleDate($this->form->party['birthDate'] ?? null);
        $encodedBirthDate = Carbon::create(1899, 12, 31, 0, 0, 0, 'Europe/Kyiv')->addDays((int) substr($taxId, 0, 5));

        if ($birthDate && !$encodedBirthDate->isSameDay($birthDate)) {
            return __('employees.tax_id_birth_date_warning');
        }

        return null;
    }

    /**
     * Open the deactivation dialog for an APPROVED employee the user may deactivate.
     *
     * @param  int  $id
     * @return void
     */
    public function showModalDeactivate(int $id): void
    {
        $employee = Employee::find($id);

        if (!$employee) {
            return;
        }

        if (Auth::user()->cannot('deactivate', $employee)) {
            Session::flash('error', __('employees.policy.deactivate_denied'));

            return;
        }

        $this->employeeIdToDeactivate = $id;
        $this->employeeToDeactivateName = $employee->full_name
            ?? ($employee->last_name . ' ' . $employee->first_name);
        $this->isDoctorToDeactivate = ($employee->employeeType ?? '') === Role::DOCTOR->value;
        $this->deactivationStatus = Status::STOPPED->value;
        $this->deactivationEarliestEndDate = $this->parseFlexibleDate($employee->startDate)?->format('Y-m-d') ?? '';
        $this->deactivationEndDate = $this->defaultDeactivationEndDate($employee->startDate ?? '');
        $this->showDeactivateModal = true;
    }

    /**
     * Clear the end date for ENTERED_IN_ERROR and restore the default one for STOPPED.
     *
     * @param  string  $value
     * @return void
     */
    public function updatedDeactivationStatus(string $value): void
    {
        if ($value === Status::ENTERED_IN_ERROR->value) {
            $this->deactivationEndDate = '';
        } elseif ($this->deactivationEndDate === '' && $this->employeeIdToDeactivate) {
            $employee = Employee::find($this->employeeIdToDeactivate);
            $this->deactivationEndDate = $this->defaultDeactivationEndDate($employee?->startDate ?? '');
        }
    }

    /**
     * Deactivate the selected employee in eHealth, then revoke its local roles and scopes.
     * Logs out when the employee belongs to the party of the session user or the eHealth token is no longer valid,
     * because eHealth revokes the role and the token of that user.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-medical-service-provider-integration-layer/PATCH/api/employees/{id}/actions/deactivate
     *
     * @return mixed Redirect of the logout, or null
     */
    public function deactivate(): mixed
    {
        $employee = Employee::find($this->employeeIdToDeactivate);

        if (!$employee) {
            $this->resetDeactivateState();

            return null;
        }

        if (Auth::user()->cannot('deactivate', $employee)) {
            Session::flash('error', __('employees.policy.deactivate_denied'));

            return null;
        }

        $status = in_array($this->deactivationStatus, [Status::STOPPED->value, Status::ENTERED_IN_ERROR->value], true)
            ? $this->deactivationStatus
            : Status::STOPPED->value;
        $formattedEndDate = null;

        if ($status === Status::STOPPED->value) {
            $today = $this->kyivToday();
            $startDate = $this->parseFlexibleDate($employee->startDate);
            $endDate = $this->parseFlexibleDate(trim($this->deactivationEndDate)) ?? $today;

            if ($startDate && $endDate->lt($startDate)) {
                $this->addError('deactivationEndDate', __('employees.deactivation_end_date_before_start'));

                return null;
            }

            if ($endDate->gt($today)) {
                $this->addError('deactivationEndDate', __('employees.deactivation_end_date_in_future'));

                return null;
            }

            $formattedEndDate = $endDate->format('Y-m-d');
        }

        try {
            EHealth::employee()->deactivate($employee->uuid, $formattedEndDate, $status);
        } catch (Exception $exception) {
            Log::error('Employee deactivation failed', [
                'employee_id' => $employee->id,
                'error' => $exception->getMessage(),
            ]);

            $this->resetDeactivateState();

            if ($exception instanceof EHealthResponseException && $exception->getCode() === 401) {
                return app(Logout::class)(message: __('errors.ehealth.messages.invalid_access_token'));
            }

            Session::flash('error', __('employees.requestError', ['error' => $this->translateRequestError($exception->getMessage())]));

            return null;
        }

        $employee->update([
            'status' => $status,
            'end_date' => $formattedEndDate,
            'is_active' => false,
        ]);

        $this->deactivateEmployeeRole($employee);
        $this->resetDeactivateState();

        $sessionUser = Auth::guard('ehealth')->user() ?? Auth::guard('web')->user();

        if ($sessionUser instanceof User && (int) $employee->partyId === (int) $sessionUser->partyId) {
            return app(Logout::class)(message: __('employees.dismissalSuccess'));
        }

        $this->completeDeactivation();

        return null;
    }

    /**
     * Report a successful deactivation of an employee of another party.
     *
     * @return void
     */
    protected function completeDeactivation(): void
    {
        Session::flash('success', __('employees.dismissalSuccess'));
    }

    /**
     * Close the deactivation dialog and reset its state.
     *
     * @return void
     */
    protected function resetDeactivateState(): void
    {
        $this->showDeactivateModal = false;
        $this->employeeIdToDeactivate = null;
        $this->employeeToDeactivateName = null;
        $this->isDoctorToDeactivate = false;
        $this->deactivationEndDate = '';
        $this->deactivationEarliestEndDate = '';
        $this->deactivationStatus = Status::STOPPED->value;
        $this->resetErrorBag('deactivationEndDate');
    }

    /**
     * Revoke the Spatie role of the deactivated employee type for linked users,
     * unless another APPROVED employee of the same type remains in this legal entity.
     * Keeps only the direct eHealth scopes granted by the remaining roles, so the next login
     * does not request scopes eHealth no longer allows.
     *
     * @param  Employee  $employee
     * @return void
     */
    protected function deactivateEmployeeRole(Employee $employee): void
    {
        $linkedUsers = $this->usersLinkedToEmployee($employee);

        $employee->users()->detach();

        if ($linkedUsers->isEmpty()) {
            return;
        }

        $legalEntityId = (int) $employee->legalEntityId;
        $guards = array_keys((array) config('auth.guards'));
        $savedGuard = Auth::getDefaultDriver();
        $employeeType = $employee->employeeType;

        setPermissionsTeamId($legalEntityId);

        foreach ($linkedUsers as $user) {
            if (
                is_string($employeeType)
                && $employeeType !== ''
                && !$employee->userHasOtherApprovedOfType((int) $user->id, $legalEntityId)
            ) {
                foreach ($guards as $guard) {
                    Auth::shouldUse($guard);

                    if ($user->hasRole($employeeType, $guard)) {
                        $user->removeRole(ModelsRole::findByName($employeeType, $guard));
                    }
                }

                Auth::shouldUse($savedGuard);
            }

            $user->unsetRelation('roles')->unsetRelation('permissions');
            $user->syncPermissions(
                $user->getDirectPermissions()->pluck('name')
                    ->intersect($user->getPermissionsViaRoles()->pluck('name'))
                    ->values()
                    ->all()
            );
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Users bound to the employee via `user_id` or the `employee_users` pivot.
     *
     * @param  Employee  $employee
     * @return Collection<int, User>
     */
    protected function usersLinkedToEmployee(Employee $employee): Collection
    {
        $users = collect();

        if ($employee->userId) {
            $owner = User::query()->without(['person'])->find($employee->userId);

            if ($owner instanceof User) {
                $users->push($owner);
            }
        }

        return $users
            ->concat($employee->users()->without(['person'])->get())
            ->unique('id')
            ->values();
    }

    /**
     * Current calendar date in Europe/Kyiv, start of day.
     *
     * @return Carbon
     */
    protected function kyivToday(): Carbon
    {
        return Carbon::now('Europe/Kyiv')->startOfDay();
    }

    /**
     * Parse a date from app display format, ISO, or Carbon into a Kyiv start-of-day value.
     *
     * @param  mixed  $value
     * @return Carbon|null
     */
    protected function parseFlexibleDate(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->copy()->timezone('Europe/Kyiv')->startOfDay();
        }

        $value = trim((string) $value);
        $formats = array_unique([config('app.date_format'), 'Y-m-d', 'd.m.Y']);

        foreach ($formats as $format) {
            if ($format === '') {
                continue;
            }

            try {
                $parsed = Carbon::createFromFormat($format, $value, 'Europe/Kyiv');

                if ($parsed !== false) {
                    return $parsed->startOfDay();
                }
            } catch (Throwable) {
            }
        }

        try {
            return Carbon::parse($value, 'Europe/Kyiv')->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Default STOPPED end date in the Y-m-d format of the date input:
     * today, or the employee start date when it is in the future.
     *
     * @param  mixed  $startDateRaw
     * @return string
     */
    protected function defaultDeactivationEndDate(mixed $startDateRaw = ''): string
    {
        $today = $this->kyivToday();
        $startDate = $this->parseFlexibleDate($startDateRaw);

        return ($startDate && $today->lt($startDate) ? $startDate : $today)->format('Y-m-d');
    }

    /**
     * Translate a known eHealth deactivation error.
     *
     * @param  string  $error
     * @return string
     */
    protected function translateRequestError(string $error): string
    {
        if (str_contains($error, 'Missing allowances: employee:deactivate')) {
            return __('employees.errors.missing_allowance_employee_deactivate');
        }

        if (preg_match("/Owner( employees)? can[’']t be deactivated/u", $error) === 1) {
            return __('employees.policy.deactivate_owner_denied');
        }

        return $error;
    }
}
