<?php

declare(strict_types=1);

namespace App\Livewire\EncounterPackage\Concerns;

use App\Classes\eHealth\EHealth;
use App\Enums\MedicalProgram\Type as MedicalProgramType;
use App\Enums\Person\EncounterStatus;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Exceptions\MedicalEvents\ClinicalStorageException;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Services\Dictionary\MedicationProgramPicker;
use App\Services\MedicalEvents\Mappers\MedicationRequestMapper;
use App\Services\MedicalEvents\MedicalRequestOwnership;
use App\Services\MedicalEvents\MedicationRequestLifecycleService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

trait ManagesEncounterEPrescription
{
    // Uses ResolvesEncounterStandaloneContext via EncounterEdit.

    public bool $showEncounterEPrescriptionDrawer = false;

    /** @var array<string, mixed> */
    public array $encounterEPrescriptionForm = [];

    /** @var list<array{uuid: string, type: string, label: string, value: string}> */
    public array $encounterEPrescriptionAuthMethods = [];

    #[Locked]
    public ?string $encounterEPrescriptionRequestIdToSign = null;

    #[Locked]
    public array $encounterEPrescriptionDraftForm = [];

    public string $encounterEPrescriptionWarningMessage = '';

    /** @var list<array{id: string, name: string}> */
    public array $encounterEPrescriptionPrograms = [];

    public string $encounterEPrescriptionSearchQuery = '';

    /**
     * Additional filters of the medication search, by query parameter of the drug list.
     *
     * @var array<string, string>
     */
    public array $encounterEPrescriptionFilters = [
        'innm_name' => '',
        'innm_dosage_form' => '',
        'medication_code_atc' => '',
        'mr_blank_type' => '',
    ];

    /**
     * Filters of the last search, so that its pages do not depend on later edits of the search fields.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $encounterEPrescriptionAppliedFilters = [];

    #[Locked]
    public int $encounterEPrescriptionSearchPage = 1;

    #[Locked]
    public int $encounterEPrescriptionSearchTotalPages = 1;

    /** @var list<array<string, mixed>> */
    public array $encounterEPrescriptionSearchResults = [];

    /** @var array<string, mixed>|null */
    public ?array $encounterEPrescriptionSelectedMedication = null;

    public bool $encounterEPrescriptionNothingFound = false;

    /**
     * Active values offered by the additional filters of the medication search.
     *
     * @return array
     */
    #[Computed]
    public function encounterEPrescriptionFilterOptions(): array
    {
        return dictionary()->basics()
            ->getMultipleFormatted(['MEDICATION_FORM', 'MR_BLANK_TYPES'])
            ->toArray();
    }

    /**
     * Wording of the drug form, unit and prescription form type codes shown by the form.
     *
     * @return array
     */
    #[Computed]
    public function encounterEPrescriptionDictionaries(): array
    {
        return dictionary()->basics()
            ->getMultipleFormatted(['MEDICATION_FORM', 'MEDICATION_UNIT', 'MR_BLANK_TYPES'], onlyActive: false)
            ->toArray();
    }

    /**
     * Unit the quantity and doses are entered in, worded as in the dictionary.
     *
     * @return string
     */
    #[Computed]
    public function encounterEPrescriptionUnitLabel(): string
    {
        $unit = $this->encounterEPrescriptionForm['medication_unit'] ?? '';

        // Until a drug is selected the form holds a placeholder rather than a unit code
        if ($unit === '' || $this->encounterEPrescriptionSelectedMedication === null) {
            return $unit;
        }

        return $this->encounterEPrescriptionDictionaries['MEDICATION_UNIT'][$unit];
    }

    #[Computed]
    public function encounterEPrescriptionCategories(): array
    {
        try {
            return dictionary()->basics()->byName('MEDICATION_REQUEST_CATEGORY')->asCodeDescription()->all();
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    public function openEncounterEPrescriptionDrawer(): void
    {
        $encounter = $this->resolveEncounterModelForStandalone();
        if ($encounter === null) {
            return;
        }

        $status = $encounter->status instanceof EncounterStatus
            ? $encounter->status
            : EncounterStatus::tryFrom((string) $encounter->status);

        if ($status !== EncounterStatus::FINISHED) {
            Session::flash('error', __('Електронний рецепт без плану лікування можна створити лише після завершення взаємодії.'));

            return;
        }

        $this->loadEncounterEPrescriptionAuthMethods($encounter);
        $this->loadEncounterEPrescriptionPrograms();
        $this->invalidateEncounterEPrescriptionDraft();

        $this->encounterEPrescriptionForm = [
            'medication_id' => '',
            'program_id' => '',
            'category' => array_key_exists('community', $this->encounterEPrescriptionCategories)
                ? 'community'
                : (array_key_first($this->encounterEPrescriptionCategories) ?? ''),
            'medication_qty' => '1',
            'medication_unit' => 'од.',
            'signature_text' => '',
            'patient_instruction' => '',
            'route' => 'oral',
            'max_dose_per_administration' => '1',
            'max_dose_per_period' => '1',
            'started_at' => now()->format((string) config('app.date_format')),
            'ended_at' => now()->addDays(30)->format((string) config('app.date_format')),
            'note' => '',
            'inform_with' => $this->encounterEPrescriptionAuthMethods[0]['value'] ?? '',
        ];

        $this->resetEncounterEPrescriptionSearch();
        $this->encounterEPrescriptionSelectedMedication = null;
        $this->resetEncounterEPrescriptionValidation();
        $this->showEncounterEPrescriptionDrawer = true;
    }

    public function closeEncounterEPrescriptionDrawer(): void
    {
        $this->showEncounterEPrescriptionDrawer = false;
        $this->encounterEPrescriptionWarningMessage = '';
        $this->resetEncounterEPrescriptionValidation();
    }

    public function updatedEncounterEPrescriptionForm(mixed $value, ?string $key): void
    {
        if ($this->encounterEPrescriptionDraftForm !== $this->encounterEPrescriptionForm) {
            $this->invalidateEncounterEPrescriptionDraft();
        }
        if ($key !== null) {
            $this->resetValidation('encounterEPrescriptionForm.' . $key);
        }
        $this->encounterEPrescriptionWarningMessage = '';
    }

    private function invalidateEncounterEPrescriptionDraft(): void
    {
        $this->encounterEPrescriptionRequestIdToSign = null;
        $this->encounterEPrescriptionDraftForm = [];
        if ($this->actionType === 'sign_eprescription') {
            $this->showSignatureModal = false;
            $this->actionType = null;
        }
    }

    private function resetEncounterEPrescriptionValidation(): void
    {
        foreach ($this->getErrorBag()->keys() as $key) {
            if (str_starts_with($key, 'encounterEPrescriptionForm.')) {
                $this->resetValidation($key);
            }
        }
    }

    /**
     * Search the drug list of the selected program by the drug name and the additional filters.
     *
     * @return void
     */
    public function searchEncounterEPrescriptionMedications(): void
    {
        $this->encounterEPrescriptionNothingFound = false;

        $query = trim($this->encounterEPrescriptionSearchQuery);
        $additionalFilters = array_filter([
            'innm_name' => trim($this->encounterEPrescriptionFilters['innm_name'] ?? ''),
            'innm_dosage_form' => $this->encounterEPrescriptionFilters['innm_dosage_form'] ?? '',
            'medication_code_atc' => $this->encounterEPrescriptionFilters['medication_code_atc'] ?? '',
            'mr_blank_type' => $this->encounterEPrescriptionFilters['mr_blank_type'] ?? '',
        ], filled(...));

        // The name may be left out only when an additional filter narrows the list
        if (mb_strlen($query) < 3 && ($query !== '' || $additionalFilters === [])) {
            $this->encounterEPrescriptionSearchResults = [];
            $this->encounterEPrescriptionWarningMessage = __('Введіть щонайменше 3 символи для пошуку лікарського засобу.');

            return;
        }

        $this->encounterEPrescriptionAppliedFilters = [
            ...($query !== '' ? ['innm_dosage_name' => $query] : []),
            ...$additionalFilters,
            'medical_program_id' => MedicationProgramPicker::resolve($this->encounterEPrescriptionForm['program_id'] ?? null),
        ];
        $this->loadEncounterEPrescriptionMedications(1);
    }

    /**
     * Show another page of the last medication search.
     *
     * @param  int  $page
     * @return void
     */
    public function goToEncounterEPrescriptionSearchPage(int $page): void
    {
        if ($this->encounterEPrescriptionAppliedFilters === []) {
            return;
        }

        $this->loadEncounterEPrescriptionMedications(max(1, $page));
    }

    /**
     * Clear the medication search with its additional filters and results.
     *
     * @return void
     */
    public function resetEncounterEPrescriptionSearch(): void
    {
        $this->reset(
            'encounterEPrescriptionSearchQuery',
            'encounterEPrescriptionFilters',
            'encounterEPrescriptionAppliedFilters',
            'encounterEPrescriptionSearchPage',
            'encounterEPrescriptionSearchTotalPages',
            'encounterEPrescriptionSearchResults',
            'encounterEPrescriptionNothingFound',
            'encounterEPrescriptionWarningMessage',
        );
    }

    /**
     * Load a page of drugs that match the filters of the last search.
     *
     * @param  int  $page
     * @return void
     */
    protected function loadEncounterEPrescriptionMedications(int $page): void
    {
        try {
            $response = EHealth::drug()->getMany([
                ...$this->encounterEPrescriptionAppliedFilters,
                'page' => $page,
                'page_size' => 20,
            ]);
            $this->encounterEPrescriptionSearchResults = collect($response->validate())
                ->map(static function (array $drug): array {
                    return [
                        'id' => (string) ($drug['id'] ?? ''),
                        'name' => (string) ($drug['name'] ?? ''),
                        'innm_name' => collect($drug['ingredients'] ?? [])->pluck('name')->filter()->implode(', ') ?: (string) ($drug['innm_name'] ?? ''),
                        'innm_dosage_form' => (string) ($drug['form'] ?? $drug['innm_dosage_form'] ?? ''),
                        'ingredients' => is_array($drug['ingredients'] ?? null) ? $drug['ingredients'] : [],
                        'packages' => is_array($drug['packages'] ?? null) ? $drug['packages'] : [],
                        'mr_blank_type' => $drug['mr_blank_type'] ?? null,
                        'dosage_form_is_dosed' => $drug['dosage_form_is_dosed'] ?? null,
                        'daily_dosage' => $drug['daily_dosage'] ?? null,
                        // The drug's own program limit comes first, its packages repeat it when the drug has none
                        'max_daily_dosage' => collect($drug['program_medications'] ?? [])
                            ->concat(collect($drug['packages'] ?? [])->pluck('program_medications')->collapse())
                            ->whereNotNull('max_daily_dosage')
                            ->value('max_daily_dosage'),
                    ];
                })
                ->filter(static fn(array $drug): bool => $drug['id'] !== '')
                ->values()
                ->all();
            $this->encounterEPrescriptionSearchPage = $page;
            $this->encounterEPrescriptionSearchTotalPages = $response->getPaging()['total_pages'] ?? 1;
            $this->encounterEPrescriptionNothingFound = $this->encounterEPrescriptionSearchResults === [];
            $this->encounterEPrescriptionWarningMessage = '';
        } catch (Throwable $exception) {
            Log::error('EncounterEdit: medication search failed for standalone eRx: ' . $exception->getMessage());
            $this->encounterEPrescriptionSearchResults = [];
            $this->encounterEPrescriptionWarningMessage = __('Не вдалося виконати пошук лікарських засобів. Спробуйте ще раз.');
        }
    }

    public function selectEncounterEPrescriptionMedication(string $medicationId): void
    {
        $selectedMedication = collect($this->encounterEPrescriptionSearchResults)
            ->first(static fn(array $drug): bool => (string) ($drug['id'] ?? '') === $medicationId);

        if (!is_array($selectedMedication)) {
            $this->encounterEPrescriptionWarningMessage = __('Не вдалося обрати лікарський засіб. Спробуйте пошукати ще раз.');

            return;
        }

        $this->encounterEPrescriptionForm['medication_id'] = $medicationId;
        $this->invalidateEncounterEPrescriptionDraft();
        $this->resetValidation('encounterEPrescriptionForm.medication_id');
        $this->encounterEPrescriptionSelectedMedication = $selectedMedication;
        try {
            $this->encounterEPrescriptionForm['medication_unit'] = new MedicationRequestMapper()->medicationUnit($selectedMedication);
        } catch (InvalidArgumentException $exception) {
            $this->encounterEPrescriptionForm['medication_unit'] = '';
            $this->encounterEPrescriptionWarningMessage = $exception->getMessage();

            return;
        }

        $packageStep = $this->resolveEncounterMedicationPackageStep($selectedMedication);
        if ($packageStep > 0) {
            $this->encounterEPrescriptionForm['medication_qty'] = (string) $packageStep;
            $this->resetValidation('encounterEPrescriptionForm.medication_qty');
        }

        // Hide the result list after pick — selected row styling was unreadable in dark mode
        $this->resetEncounterEPrescriptionSearch();
    }

    public function updatedEncounterEPrescriptionFormProgramId(): void
    {
        $this->invalidateEncounterEPrescriptionDraft();
        $this->resetValidation('encounterEPrescriptionForm.program_id');
        $this->encounterEPrescriptionWarningMessage = '';
        $this->encounterEPrescriptionForm['medication_id'] = '';
        $this->encounterEPrescriptionSelectedMedication = null;
        $this->encounterEPrescriptionSearchResults = [];
        $this->encounterEPrescriptionNothingFound = false;
        $encounter = $this->resolveEncounterModelForStandalone();
        if ($encounter !== null) {
            $this->validateEncounterEPrescriptionProgram($encounter);
        }
    }

    public function validateEncounterEPrescription(): void
    {
        if ($this->encounterEPrescriptionRequestIdToSign !== null && $this->encounterEPrescriptionDraftForm === $this->encounterEPrescriptionForm) {
            $this->prepareEncounterEPrescriptionSigning();

            return;
        }

        $this->invalidateEncounterEPrescriptionDraft();

        $this->encounterEPrescriptionWarningMessage = '';

        try {
            $this->validate([
                'encounterEPrescriptionForm.medication_id' => 'required|string|uuid',
                'encounterEPrescriptionForm.program_id' => 'nullable|string|uuid',
                'encounterEPrescriptionForm.category' => ['required', 'string', Rule::in(array_keys($this->encounterEPrescriptionCategories))],
                'encounterEPrescriptionForm.medication_qty' => 'required|numeric|min:0.01',
                'encounterEPrescriptionForm.signature_text' => 'required|string|min:1',
                'encounterEPrescriptionForm.max_dose_per_administration' => 'required|numeric|min:0.01',
                'encounterEPrescriptionForm.max_dose_per_period' => 'required|numeric|min:0.01',
                'encounterEPrescriptionForm.started_at' => 'required|date',
                'encounterEPrescriptionForm.ended_at' => 'required|date|after_or_equal:encounterEPrescriptionForm.started_at',
                'encounterEPrescriptionForm.inform_with' => 'required|string',
            ], [
                'encounterEPrescriptionForm.ended_at.after_or_equal' => __('errors.ehealth.messages.period_end_before_start'),
            ], [
                'encounterEPrescriptionForm.medication_id' => __('ідентифікатор ЛЗ'),
                'encounterEPrescriptionForm.program_id' => __('медична програма'),
                'encounterEPrescriptionForm.category' => __('категорія'),
                'encounterEPrescriptionForm.medication_qty' => __('кількість'),
                'encounterEPrescriptionForm.signature_text' => __('сигнатура'),
                'encounterEPrescriptionForm.inform_with' => __('метод автентифікації'),
                'encounterEPrescriptionForm.started_at' => __('encounters.eprescription.course_start'),
                'encounterEPrescriptionForm.ended_at' => __('encounters.eprescription.course_end'),
                'encounterEPrescriptionForm.max_dose_per_administration' => __('encounters.eprescription.max_dose_per_administration'),
                'encounterEPrescriptionForm.max_dose_per_period' => __('encounters.eprescription.max_dose_per_period'),
            ]);
        } catch (ValidationException $exception) {
            $this->encounterEPrescriptionWarningMessage = $exception->validator->errors()->first();
            $this->setErrorBag($exception->validator->getMessageBag());
            Session::flash('error', $this->encounterEPrescriptionWarningMessage);

            return;
        }

        $medicationQty = (float) ($this->encounterEPrescriptionForm['medication_qty'] ?? 0);
        $packageStep = $this->resolveEncounterMedicationPackageStep($this->encounterEPrescriptionSelectedMedication);
        if ($packageStep > 0 && !$this->isEncounterMedicationQtyDivisible($medicationQty, $packageStep)) {
            $this->encounterEPrescriptionWarningMessage = __('Кількість ЛЗ має бути кратною фасуванню (:package_step).', ['package_step' => $packageStep]);
            Session::flash('error', $this->encounterEPrescriptionWarningMessage);

            return;
        }

        $encounter = $this->resolveEncounterModelForStandalone();
        if ($encounter === null) {
            return;
        }

        try {
            if (!$this->validateEncounterEPrescriptionProgram($encounter)) {
                return;
            }

            $employeeContext = app(MedicationRequestLifecycleService::class)->resolveEncounterEmployeeContext(
                $encounter,
                Auth::user()?->activeDoctorEmployee()?->id,
            );

            $formData = $this->encounterEPrescriptionForm;
            $formData['program_id'] = MedicationProgramPicker::resolve($formData['program_id'] ?? null);

            $this->encounterEPrescriptionRequestIdToSign = app(MedicationRequestLifecycleService::class)
                ->createEncounterDraft($encounter, $formData, $employeeContext);
            $this->encounterEPrescriptionDraftForm = $this->encounterEPrescriptionForm;

            $this->actionType = 'sign_eprescription';
            $this->showSignatureModal = true;
            Session::flash('success', __('Заявку на е-рецепт створено. Підпишіть КЕП.'));
        } catch (EHealthValidationException $exception) {
            $exception->report();
            $this->encounterEPrescriptionWarningMessage = $exception->getTranslatedMessage();
            Session::flash('error', $this->encounterEPrescriptionWarningMessage);
        } catch (ClinicalStorageException $exception) {
            $this->encounterEPrescriptionWarningMessage = $exception->getMessage();
            Session::flash('error', $this->encounterEPrescriptionWarningMessage);
        } catch (QueryException $exception) {
            $storageException = ClinicalStorageException::fromQueryException($exception, 'createEncounterEPrescription');
            $this->encounterEPrescriptionWarningMessage = $storageException->getMessage();
            Session::flash('error', $this->encounterEPrescriptionWarningMessage);
        } catch (Throwable $exception) {
            Log::error('EncounterEdit: failed to create encounter eRx: ' . $exception->getMessage());
            $this->encounterEPrescriptionWarningMessage = __('Не вдалося створити заявку на рецепт: ') . $exception->getMessage();
            Session::flash('error', $this->encounterEPrescriptionWarningMessage);
        }
    }

    public function prepareEncounterEPrescriptionSigning(): void
    {
        if ($this->encounterEPrescriptionDraftForm !== $this->encounterEPrescriptionForm) {
            $this->invalidateEncounterEPrescriptionDraft();
            Session::flash('warning', __('medication-requests.draft_form_changed'));

            return;
        }

        $this->encounterEPrescriptionWarningMessage = '';
        $this->showSignatureModal = false;
        $this->actionType = null;
        $encounter = $this->resolveEncounterModelForStandalone();
        if ($encounter === null || $this->encounterEPrescriptionRequestIdToSign === null) {
            return;
        }

        try {
            $requestRecord = app(MedicalRequestOwnership::class)->medicationForEncounter(
                $this->encounterEPrescriptionRequestIdToSign,
                $encounter,
            );
            app(MedicationRequestLifecycleService::class)->buildSignPayload($encounter, $requestRecord, '');
            $this->actionType = 'sign_eprescription';
            $this->showSignatureModal = true;
            Session::flash('success', __('Заявку на е-рецепт створено. Підпишіть КЕП.'));
        } catch (Throwable $exception) {
            Log::warning('Encounter eRx signing preflight failed', ['exceptionType' => $exception::class]);
            $this->encounterEPrescriptionWarningMessage = $exception instanceof EHealthValidationException
                ? $exception->getTranslatedMessage()
                : ($exception instanceof ModelNotFoundException
                    ? __('care-plan.document_context_unavailable')
                    : $exception->getMessage());
            Session::flash('error', $this->encounterEPrescriptionWarningMessage);
        }
    }

    public function signEncounterEPrescription(): void
    {
        if ($this->encounterEPrescriptionDraftForm !== $this->encounterEPrescriptionForm) {
            $this->invalidateEncounterEPrescriptionDraft();
            Session::flash('warning', __('medication-requests.draft_form_changed'));

            return;
        }

        if (empty($this->encounterEPrescriptionRequestIdToSign)) {
            Session::flash('error', __('Не вибрано рецепт для підписання'));
            $this->showSignatureModal = false;
            $this->actionType = null;

            return;
        }

        $encounter = $this->resolveEncounterModelForStandalone();
        if ($encounter === null) {
            $this->showSignatureModal = false;
            $this->actionType = null;

            return;
        }

        try {
            $requestRecord = app(MedicalRequestOwnership::class)
                ->medicationForEncounter(
                    (string) $this->encounterEPrescriptionRequestIdToSign,
                    $encounter,
                );

            $validated = $this->form->validate($this->form->signingRules());

            $informWith = (string) ($this->encounterEPrescriptionForm['inform_with'] ?? $requestRecord->informWith ?? '');
            if ($informWith !== '' && !str_contains($informWith, '|')) {
                $matchedAuth = collect($this->encounterEPrescriptionAuthMethods)
                    ->first(static fn(array $method): bool => (string) ($method['uuid'] ?? '') === $informWith);
                if (is_array($matchedAuth)) {
                    $informWith = (string) ($matchedAuth['value'] ?? $informWith);
                }
            }

            $result = app(MedicationRequestLifecycleService::class)->signPrescription(
                $encounter,
                $requestRecord,
                [
                    'password' => $validated['password'],
                    'knedp' => $validated['knedp'],
                    'keyContainer' => $validated['keyContainer'],
                    'medication_unit' => $this->encounterEPrescriptionForm['medication_unit'] ?? 'од.',
                    'signer_tax_id' => Auth::user()?->party?->taxId,
                ],
                $informWith,
                0.0,
            );

            $this->showSignatureModal = false;
            $this->actionType = null;
            $this->encounterEPrescriptionRequestIdToSign = null;
            $this->encounterEPrescriptionDraftForm = [];

            $message = $result['success_message']
                ?? __('Електронний рецепт успішно створено без плану лікування.');
            Session::flash('success', $message);
            if (!empty($result['warning_message'])) {
                Session::flash('warning', $result['warning_message']);
            }
            $this->showEncounterEPrescriptionDrawer = false;
            $this->encounterEPrescriptionForm = [];
            $this->encounterEPrescriptionSearchResults = [];
            $this->encounterEPrescriptionSelectedMedication = null;
            $this->afterEncounterEPrescriptionSigned();
        } catch (ModelNotFoundException) {
            Session::flash('error', __('care-plan.document_context_unavailable'));
            $this->showSignatureModal = false;
            $this->actionType = null;

        } catch (ValidationException $exception) {
            $message = $exception->validator->errors()->first() ?: __('Перевірте дані КЕП і спробуйте ще раз.');
            Session::flash('error', $message);
            $this->setErrorBag($exception->validator->getMessageBag());
        } catch (EHealthValidationException $exception) {
            $exception->report();
            $message = $exception->getTranslatedMessage();
            Session::flash('error', $message);
            $this->showSignatureModal = false;
            $this->actionType = null;
        } catch (Throwable $exception) {
            Log::error('EncounterEdit: failed to sign encounter eRx: ' . $exception->getMessage());
            $message = __('Не вдалося підписати рецепт: ') . $exception->getMessage();
            Session::flash('error', $message);
            $this->showSignatureModal = false;
            $this->actionType = null;
        }
    }

    protected function loadEncounterEPrescriptionAuthMethods(Encounter $encounter): void
    {
        $this->encounterEPrescriptionAuthMethods = [];
        $person = Person::find($encounter->person_id);
        if ($person === null || empty($person->uuid)) {
            return;
        }

        try {
            $authMethods = EHealth::person()->getAuthMethods($person->uuid)->getData();
            if (!is_array($authMethods)) {
                return;
            }

            $this->encounterEPrescriptionAuthMethods = collect($authMethods)->map(static function (array $method): array {
                $uuid = (string) ($method['id'] ?? $method['uuid'] ?? '');
                $type = (string) ($method['type'] ?? '');
                $phone = (string) ($method['phone_number'] ?? $method['value'] ?? '');
                $value = $uuid;
                if ($uuid !== '') {
                    $value = "{$uuid}|{$type}|{$phone}";
                }

                return [
                    'uuid' => $uuid,
                    'type' => $type,
                    'label' => trim($type . ($phone !== '' ? ' · ' . $phone : '')),
                    'value' => $value,
                ];
            })->filter(static fn(array $m): bool => $m['uuid'] !== '')->values()->all();
        } catch (Throwable $exception) {
            Log::warning('EncounterEdit: failed to load auth methods for eRx: ' . $exception->getMessage());
        }
    }

    protected function validateEncounterEPrescriptionProgram(Encounter $encounter): bool
    {
        $programId = $this->encounterEPrescriptionForm['program_id'] ?? '';
        if (!filled($programId)) {
            return true;
        }

        try {
            $program = dictionary()->medicalPrograms()->firstWhere('id', $programId);
            $available = $program !== null && MedicationProgramPicker::forCurrentUser(collect([$program]))->isNotEmpty();
        } catch (Throwable $exception) {
            $available = false;
        }

        $message = null;
        if (!$available) {
            $message = __('medication-programs.unavailable');
        } elseif (!MedicationProgramPicker::matchesDiagnosis($program, [])) {
            $codings = MedicalEventsRepository::encounter()->primaryDiagnosisConditions($encounter)
                ->flatMap(static fn($condition) => $condition->code?->coding ?? collect())
                ->map(static fn($coding): array => ['system' => $coding->system, 'code' => $coding->code])
                ->all();
            if (!MedicationProgramPicker::matchesDiagnosis($program, $codings)) {
                $message = __('medication-programs.diagnosis_mismatch');
            }
        }

        if ($message !== null) {
            $this->encounterEPrescriptionWarningMessage = $message;
            $this->addError('encounterEPrescriptionForm.program_id', $message);
            Session::flash('error', $message);

            return false;
        }

        return true;
    }

    protected function loadEncounterEPrescriptionPrograms(): void
    {
        try {
            $programs = dictionary()->medicalPrograms()
                ->filter(static fn(array $program): bool => strtoupper((string) ($program['type'] ?? '')) === MedicalProgramType::MEDICATION->value);

            $this->encounterEPrescriptionPrograms = MedicationProgramPicker::forCurrentUser($programs)
                ->reject(static fn(array $program): bool => ($program['id'] ?? '') === MedicationProgramPicker::DEFAULT_ID)
                ->filter(static fn(array $program): bool => ($program['medication_request_allowed'] ?? true) !== false
                    && !data_get($program, 'medical_program_settings.care_plan_required', false))
                ->map(static fn(array $program): array => [
                    'id' => (string) ($program['id'] ?? ''),
                    'name' => (string) ($program['name'] ?? ''),
                ])
                ->filter(static fn(array $program): bool => $program['id'] !== '' && $program['name'] !== '')
                ->values()
                ->all();
        } catch (Throwable $exception) {
            Log::warning('EncounterEdit: failed to load medical programs for standalone eRx', [
                'exceptionType' => $exception::class,
            ]);
            $this->encounterEPrescriptionPrograms = [];
        }
    }

    protected function resolveEncounterMedicationPackageStep(?array $medication): float
    {
        if (!is_array($medication) || $medication === []) {
            return 0.0;
        }

        $packages = $medication['packages'] ?? [];
        if (!is_array($packages) || $packages === [] || !is_array($packages[0])) {
            return 0.0;
        }

        $minQty = (float) ($packages[0]['package_min_qty'] ?? 0);
        if ($minQty > 0) {
            return $minQty;
        }

        $packageQty = (float) ($packages[0]['package_qty'] ?? 0);

        return $packageQty > 0 ? $packageQty : 0.0;
    }

    protected function isEncounterMedicationQtyDivisible(float $quantity, float $step): bool
    {
        if ($step <= 0) {
            return true;
        }

        $quotient = $quantity / $step;

        return abs($quotient - round($quotient)) < 1e-6;
    }
    protected function afterEncounterEPrescriptionSigned(): void {}

}
