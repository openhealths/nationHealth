<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Concerns;

use App\Classes\eHealth\EHealth;
use App\Enums\CarePlanStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\CarePlanActivity;
use App\Repositories\CarePlanActivityRepository;
use App\Repositories\CarePlanRepository;
use App\Repositories\Repository;
use App\Services\Dictionary\Collections\BasicDictionaryCollection;
use App\Services\Dictionary\ServiceSearch;
use App\Services\Dictionary\MedicationProgramPicker;
use App\Services\MedicalEvents\CarePlanActivityValidationService;
use App\Services\MedicalEvents\DeviceProgramParticipationGuard;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;
use UnitEnum;

trait ManagesCarePlanActivities
{
    public bool $confirmingActivityDeletion = false;

    #[Locked]
    public ?int $activityToDelete = null;

    #[Locked]
    public string $deviceSelectionWarning = '';

    #[Locked]
    public int $deviceSearchTotalPages = 1;

    #[Locked]
    public int $deviceSearchTotalEntries = 0;

    public string $deviceSearchModelNumber = '';

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $deviceSearchCatalog = [];

    /**
     * Additional filters of the medication search, by query parameter of the eHealth drug list.
     *
     * @var array<string, string>
     */
    public array $medicationFilters = [
        'innm_name' => '',
        'innm_dosage_form' => '',
        'medication_code_atc' => '',
        'mr_blank_type' => '',
    ];

    public function updatedSelectedProgram(): void
    {
        $this->activityForm['program'] = $this->selectedProgram;

        if (!empty($this->activityForm['id'])) {
            $this->selectedProduct = null;
            $this->activityForm['product_reference'] = '';
            $this->activityForm['product_codeable_concept'] = '';
        }

        $this->searchQuery = '';
        $this->searchResults = [];
        $this->searchPage = 1;

        if ($this->showMedicalDeviceSearchDrawer) {
            $this->loadMedicalDeviceSearchResults();
        }
    }

    public function initActivityForm(string $kind): void
    {
        $this->authorizeCarePlanActivityWrite();
        if ($this->guardTerminalCarePlanMutation()) {
            return;
        }

        $this->resetActivitySelectionState($kind);

        $this->activityForm = [
            'id' => null,
            'kind' => $kind,
            'program' => $this->selectedProgram,
            'quantity' => '1',
            'quantity_system' => str_contains(strtolower($kind), 'medication')
                ? 'MEDICATION_UNIT'
                : (str_contains(strtolower($kind), 'device') ? 'device_unit' : 'SERVICE_UNIT'),
            'quantity_code' => str_contains(strtolower($kind), 'device') ? '' : 'PIECE',
            'daily_amount' => str_contains(strtolower($kind), 'medication') ? '1' : '',
            'daily_amount_system' => str_contains(strtolower($kind), 'medication') ? 'MEDICATION_UNIT' : '',
            'daily_amount_code' => str_contains(strtolower($kind), 'medication') ? 'PIECE' : '',
            'reason_code' => '',
            'reason_reference' => '',
            'goal' => '',
            'description' => '',
            'scheduled_period_start' => now()->format('d.m.Y'),
            'scheduled_period_end' => now()->addDays(10)->format('d.m.Y'),
            'product_reference' => '',
            'product_codeable_concept' => '',
        ];
    }

    public function editActivity(int $activityId, CarePlanActivityRepository $repository): void
    {
        $this->authorizeCarePlanActivityWrite();
        $activity = $this->ownedActivity($activityId);
        if (!$activity) {
            return;
        }

        $this->activityForm = [
            'id' => $activity->id,
            'kind' => $activity->resolvedKind(),
            'program' => $activity->program ?? '',
            'quantity' => is_array($activity->quantity) ? ($activity->quantity['value'] ?? '') : $activity->quantity,
            'quantity_system' => $activity->quantitySystem ?? '',
            'quantity_code' => $activity->quantityCode ?? '',
            'daily_amount' => $activity->dailyAmount ?? '',
            'daily_amount_system' => $activity->dailyAmountSystem ?? '',
            'daily_amount_code' => $activity->dailyAmountCode ?? '',
            'reason_code' => $activity->reasonCode ?? '',
            'reason_reference' => $activity->reasonReference ?? '',
            'goal' => is_array($activity->goal) ? (string) ($activity->goal[0] ?? '') : (string) ($activity->goal ?? ''),
            'description' => $activity->description ?? '',
            'scheduled_period_start' => $activity->scheduledPeriodStart?->format('d.m.Y') ?? '',
            'scheduled_period_end' => $activity->scheduledPeriodEnd?->format('d.m.Y') ?? '',
            'product_reference' => $activity->productReference ?? '',
            'product_reference_type' => $activity->productReferenceType,
            'product_codeable_concept' => $activity->productCodeableConcept ?? '',
        ];

        // Load pre-selected product info
        $this->selectedProduct = null;
        if (!empty($activity->productReference)) {
            try {
                $kindLower = strtolower($this->activityForm['kind']);
                if (str_contains($kindLower, 'service')) {
                    $this->selectedProduct = dictionary()->services()->flattened()
                        ->firstWhere('id', $activity->productReference);
                } elseif (str_contains($kindLower, 'medication')) {
                    $programId = $this->activityForm['program'] ?? $activity->program;
                    $filters = ['innm_dosage_id' => $activity->productReference];
                    if (!empty($programId)) {
                        $filters['medical_program_id'] = $programId;
                    }
                    $response = EHealth::drug()->getMany($filters);
                    $data = $response->getData();
                    if (empty($data)) {
                        $response = EHealth::drug()->getMany(['innm_id' => $activity->productReference]);
                        $data = $response->getData();
                    }
                    if (!empty($data)) {
                        $this->selectedProduct = $data[0];
                    }
                } elseif (str_contains($kindLower, 'device')) {
                    $programId = $this->activityForm['program'] ?? $activity->program;
                    $filters = !empty($programId) ? ['medical_program_id' => $programId] : [];
                    $reference = (string) $activity->productReference;
                    $devices = $this->resolveDevicesByExactUuid($reference, $filters);
                    $this->selectedProduct = isset($devices[0]) ? $this->compactDeviceForState($devices[0]) : null;
                    if ($this->selectedProduct === null && $reference !== '') {
                        $this->selectedProduct = [
                            'id' => $reference,
                            'uuid' => $reference,
                            'name' => __('care-plan.device_name_unavailable'),
                        ];
                    }
                }
            } catch (Exception $e) {
                Log::warning('CarePlanShow: failed to preload product reference: ' . $e->getMessage());
            }
        }

        // Initialize linked justification grounds
        $this->linkedGrounds = [];
        if (!empty($activity->reasonReference)) {
            foreach ($activity->reasonReference as $ref) {
                $parts = explode('/', $ref);
                if (count($parts) === 2) {
                    $this->addLinkedGround($parts[0], $parts[1]);
                } else {
                    $uuid = $ref;
                    if (collect($this->availableConditions)->contains('uuid', $uuid)) {
                        $this->addLinkedGround('Condition', $uuid);
                    } elseif (collect($this->availableReports)->contains('uuid', $uuid)) {
                        $this->addLinkedGround('DiagnosticReport', $uuid);
                    } elseif (collect($this->availableObservations)->contains('uuid', $uuid)) {
                        $this->addLinkedGround('Observation', $uuid);
                    } else {
                        $this->addLinkedGround('Condition', $uuid);
                    }
                }
            }
        }

        $kindLower = strtolower($this->activityForm['kind']);
        $this->selectedProgram = $activity->program ?? '';
        if ($this->selectedProgram === '') {
            $this->selectedProgram = match (true) {
                str_contains($kindLower, 'medication') => $this->resolveMedicationProgramId() ?? '',
                // Keep empty for devices — program is optional.
                default => '',
            };
        }
        $this->activityForm['program'] = $this->selectedProgram;

        if (str_contains($kindLower, 'service')) {
            $this->showServiceDrawer = true;
        } elseif (str_contains($kindLower, 'medication')) {
            $this->showMedicationFormDrawer = true;
        } elseif (str_contains($kindLower, 'device')) {
            $this->showMedicalDeviceFormDrawer = true;
        } else {
            $this->showServiceDrawer = true;
        }
    }

    public function openMedicalDeviceSearch(): void
    {
        // Program is optional: empty selectedProgram means a device request without
        // medical program (usable as Encounter Package based_on later).
        $this->activityForm['program'] = filled($this->selectedProgram) ? $this->selectedProgram : null;
        $this->showMedicalDeviceDrawer = false;
        $this->showMedicalDeviceSearchDrawer = true;
        $this->searchPage = 1;
        $this->loadMedicalDeviceSearchResults();
    }

    public function resetDeviceSearchFilters(): void
    {
        $this->searchQuery = '';
        $this->deviceSearchModelNumber = '';
        $this->searchPage = 1;
        $this->loadMedicalDeviceSearchResults();
    }

    public function goToDeviceSearchPage(int $page): void
    {
        $this->searchPage = max(1, $page);
        $this->paginateDeviceSearchResults();
    }

    public function updatedSearchQuery(): void
    {
        if (!$this->showMedicalDeviceSearchDrawer) {
            return;
        }

        $this->searchPage = 1;
        $this->loadMedicalDeviceSearchResults();
    }

    public function updatedDeviceSearchModelNumber(): void
    {
        if (!$this->showMedicalDeviceSearchDrawer) {
            return;
        }

        $this->searchPage = 1;
        $this->loadMedicalDeviceSearchResults();
    }

    public function confirmDeleteActivity(int $activityId): void
    {
        $this->authorizeCarePlanActivityWrite();
        if ($this->guardTerminalCarePlanMutation()) {
            return;
        }

        $this->activityToDelete = $activityId;
        $this->confirmingActivityDeletion = true;
    }

    public function cancelDeleteActivity(): void
    {
        $this->confirmingActivityDeletion = false;
        $this->activityToDelete = null;
    }

    public function deleteActivity(int $activityId, CarePlanActivityRepository $repository): void
    {
        $this->authorizeCarePlanActivityWrite();
        $activity = $repository->findById($activityId);
        if (!$activity || $activity->carePlanId !== $this->carePlan->id) {
            Session::flash('error', __('care-plan.activity_not_found'));
            $this->cancelDeleteActivity();

            return;
        }

        $statusVal = $activity->status instanceof UnitEnum
            ? $activity->status->value
            : $activity->status;
        $activityStatus = strtolower(is_array($statusVal)
            ? ($statusVal['coding'][0]['code'] ?? ($statusVal['text'] ?? ''))
            : (string) $statusVal);

        if ($activityStatus !== CarePlanStatus::DRAFT->value) {
            Session::flash('error', __('care-plan.activity_delete_only_draft'));
            $this->cancelDeleteActivity();

            return;
        }

        if (!$repository->deleteById($activityId)) {
            Session::flash('error', __('care-plan.activity_delete_has_referrals'));
            $this->cancelDeleteActivity();

            return;
        }

        $this->cancelDeleteActivity();
        Session::flash('success', __('care-plan.activity_deleted'));
        $this->refreshCarePlan();
    }

    public function saveActivity(CarePlanActivityRepository $repository): void
    {
        $this->persistActivityDraft($repository, andSign: false);
    }

    /**
     * Persist the local activity draft, then open the KEP modal for sign_activity.
     */
    public function saveActivityAndSign(CarePlanActivityRepository $repository): void
    {
        $this->persistActivityDraft($repository, andSign: true);
    }

    /**
     * @return void
     */
    protected function persistActivityDraft(CarePlanActivityRepository $repository, bool $andSign): void
    {
        $this->authorizeCarePlanActivityWrite();
        $usesAlternativeSchedule = false;
        if (!empty($this->activityForm['id'])) {
            $activity = $this->ownedActivity((int) $this->activityForm['id']);
            $usesAlternativeSchedule = $activity->scheduledTiming !== null || $activity->scheduledString !== null;
            if ($activity->status !== CarePlanStatus::DRAFT->value) {
                Session::flash('error', __('care-plan.activity_delete_only_draft'));

                return;
            }
        }
        $kindLower = strtolower((string) ($this->activityForm['kind'] ?? ''));
        if (str_contains($kindLower, 'medication')) {
            $this->activityForm['program'] = $this->resolveMedicationProgramId();
        } elseif (str_contains($kindLower, 'device')) {
            // Keep explicit empty — do not auto-pick a default device program.
            $this->activityForm['program'] = filled($this->selectedProgram) ? $this->selectedProgram : null;
        } elseif (!empty($this->selectedProgram)) {
            $this->activityForm['program'] = $this->selectedProgram;
        }

        $this->syncDeviceProductReferenceFromSelection();

        $programId = $this->activityForm['program'] ?? $this->selectedProgram ?? null;
        $periodRule = !empty($programId) && !$usesAlternativeSchedule ? 'required|string' : 'nullable|string';

        $rules = [
            'activityForm.kind' => 'required|string',
            'activityForm.scheduled_period_start' => $periodRule,
            'activityForm.scheduled_period_end' => $periodRule,
            'activityForm.quantity' => 'nullable|numeric',
            'activityForm.quantity_system' => 'nullable|string',
            'activityForm.quantity_code' => 'nullable|string',
            'activityForm.daily_amount' => 'nullable|numeric',
            'activityForm.daily_amount_system' => 'nullable|string',
            'activityForm.daily_amount_code' => 'nullable|string',
            'activityForm.description' => 'nullable|string',
            'activityForm.product_reference' => 'nullable|string',
            'activityForm.program' => 'nullable|string',
            'activityForm.reason_code' => 'nullable|string',
            'activityForm.goal' => 'nullable|string',
        ];

        $kindLower = strtolower($this->activityForm['kind']);
        if (str_contains($kindLower, 'device')) {
            $rules['activityForm.quantity'] = !empty($programId) ? 'required|integer|min:1' : 'nullable|integer|min:1';
            $rules['activityForm.product_reference'] = 'nullable|uuid|required_without:activityForm.product_codeable_concept';

            $allowedCodeTypes = $this->resolveDeviceRequestAllowedCodeTypes($programId);
            $requiresClassificationOnly = in_array('CLASSIFICATION_TYPE', $allowedCodeTypes, true)
                && !in_array('DEVICE_DEFINITION', $allowedCodeTypes, true);

            if ($requiresClassificationOnly) {
                $rules['activityForm.product_codeable_concept'] = 'required|string';
                $rules['activityForm.product_reference'] = 'prohibited';
            } else {
                $rules['activityForm.product_codeable_concept'] = 'nullable|string|required_without:activityForm.product_reference';
            }
        }

        if (str_contains($kindLower, 'medication')) {
            $rules['activityForm.daily_amount'] = 'required|numeric|min:0.01';
            $rules['activityForm.quantity_code'] = 'required|string';
        }

        if (str_contains($kindLower, 'service')) {
            $this->activityForm['quantity_system'] = 'SERVICE_UNIT';
            $rules['activityForm.quantity'] = !empty($programId) ? 'required|numeric|gt:0' : 'nullable|numeric|gt:0';
            $rules['activityForm.quantity_code'] = 'required_with:activityForm.quantity|in:PIECE,MINUTE';
        }

        $activityValidation = app(CarePlanActivityValidationService::class);
        $programPayload = $this->resolveMedicalProgramPayload(is_string($programId) ? $programId : null);

        if ($programPayload !== null) {
            $providingBlock = $activityValidation->providingConditionsBlockReason($this->carePlan, $programPayload);
            if ($providingBlock !== null) {
                Session::flash('error', $providingBlock);
                $this->addError('activityForm.program', $providingBlock);

                return;
            }

            $codings = collect($this->carePlan->addresses ?? [])->flatMap(
                static fn (array $address): array => $address['coding'] ?? []
            )->all();
            if (!MedicationProgramPicker::matchesDiagnosis($programPayload, $codings)) {
                $message = __('care-plan.medical_program_diagnosis_mismatch');
                Session::flash('error', $message);
                $this->addError('activityForm.program', $message);

                return;
            }
        }

        $rehabBlock = $activityValidation->rehabReasonReferenceBlockReason($this->carePlan, $this->linkedGrounds);
        if ($rehabBlock !== null) {
            Session::flash('error', $rehabBlock);
            $this->addError('linkedGrounds', $rehabBlock);

            return;
        }

        try {
            $validated = $this->validate($rules);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());
            Session::flash('error', $exception->validator->errors()->first());

            return;
        }

        $activityStart = convertToYmd($validated['activityForm']['scheduled_period_start']);
        $activityEnd = convertToYmd($validated['activityForm']['scheduled_period_end']);
        $periodError = $usesAlternativeSchedule && $activityStart === '' && $activityEnd === ''
            ? null : $this->validateActivityPeriodAgainstCarePlan($activityStart, $activityEnd);
        if ($periodError !== null) {
            Session::flash('error', $periodError);
            $this->addError('activityForm.scheduled_period_start', $periodError);

            return;
        }

        if (str_contains($kindLower, 'medication')) {
            $product = $this->selectedProduct;

            if (empty($product) && !empty($this->activityForm['product_reference'])) {
                try {
                    $response = EHealth::drug()->getMany(['innm_dosage_id' => $this->activityForm['product_reference']]);
                    $data = $response->getData();
                    if (empty($data)) {
                        $response = EHealth::drug()->getMany(['innm_id' => $this->activityForm['product_reference']]);
                        $data = $response->getData();
                    }
                    if (!empty($data)) {
                        $product = $data[0];
                    }
                } catch (Throwable $e) {
                    // ignore
                }
            }

            if (!empty($product)) {
                $expectedUnit = $this->resolveMedicationDenumeratorUnit($product);
                $quantityCode = strtoupper((string) ($validated['activityForm']['quantity_code'] ?? ''));
                if ($quantityCode !== strtoupper($expectedUnit)) {
                    $message = __('care-plan.medication_unit_mismatch', ['unit' => $expectedUnit]);
                    Session::flash('error', $message);
                    $this->addError('activityForm.quantity_code', $message);

                    return;
                }

                $packageStep = (float) ($product['packages'][0]['package_min_qty'] ?? 0);
                if ($packageStep <= 0) {
                    $packageStep = (float) ($product['packages'][0]['package_qty'] ?? 0);
                }
                $quantity = (float) ($validated['activityForm']['quantity'] ?? 0);
                if ($packageStep > 0) {
                    $quotient = $quantity / $packageStep;
                    if (abs($quotient - round($quotient)) > 1e-6) {
                        $message = __('care-plan.medication_qty_packaging', ['count' => $packageStep]);
                        Session::flash('error', $message);
                        $this->addError('activityForm.quantity', $message);

                        return;
                    }
                }
            } elseif (!empty($this->activityForm['product_reference'])) {
                $message = __('Не вдалося перевірити одиниці виміру препарату. Будь ласка, знайдіть і оберіть препарат зі списку ще раз.');
                Session::flash('error', $message);
                $this->addError('activityForm.quantity_code', $message);

                return;
            }
        }

        if (str_contains($kindLower, 'device') && !empty($this->selectedProduct)) {
            $programForDevice = $validated['activityForm']['program']
                ?? ($this->activityForm['program']
                    ?? (filled($this->selectedProgram) ? $this->selectedProgram : null));
            // Program participation constraints only apply when a medical program is chosen.
            if (filled($programForDevice)) {
                $guard = app(DeviceProgramParticipationGuard::class);
                if (!$guard->deviceAllowsCarePlanActivity($this->selectedProduct, $programForDevice)) {
                    $message = __('care-plan.device_care_plan_activity_not_allowed');
                    Session::flash('error', $message);
                    $this->addError('activityForm.product_reference', $message);

                    return;
                }
            }

            $packaging = $this->selectedProduct['packaging'] ?? [];
            $packagingCount = (int) ($packaging['packaging_count'] ?? 0);
            $packagingUnit = isset($packaging['packaging_unit'])
                ? $this->normalizeDeviceUnitCode((string) $packaging['packaging_unit'])
                : null;
            $quantity = (int) ($validated['activityForm']['quantity'] ?? 0);
            $quantityCode = $this->normalizeDeviceUnitCode((string) ($validated['activityForm']['quantity_code'] ?? ''));

            if ($packagingUnit !== null && $quantityCode !== '' && strcasecmp($packagingUnit, $quantityCode) !== 0) {
                $message = __('care-plan.device_quantity_unit_mismatch', ['unit' => $packagingUnit]);
                Session::flash('error', $message);
                $this->addError('activityForm.quantity_code', $message);

                return;
            }

            if ($packagingCount > 0 && $quantity % $packagingCount !== 0) {
                $message = __('care-plan.device_quantity_packaging', ['count' => $packagingCount]);
                Session::flash('error', $message);
                $this->addError('activityForm.quantity', $message);

                return;
            }

            // Persist dictionary-normalized unit code for the eHealth payload.
            if ($packagingUnit !== null) {
                $this->activityForm['quantity_code'] = $packagingUnit;
                $validated['activityForm']['quantity_code'] = $packagingUnit;
            }
            $this->activityForm['quantity_system'] = 'device_unit';
            $validated['activityForm']['quantity_system'] = 'device_unit';
        }

        // Compile reason reference identifiers from linked justifications
        $reasonReferences = collect($this->linkedGrounds)->map(fn ($g) => $g['type'] . '/' . $g['uuid'])->toArray();

        $program = !empty($validated['activityForm']['program']) ? $validated['activityForm']['program'] : null;
        if (str_contains(strtolower($validated['activityForm']['kind']), 'medication') && empty($program)) {
            $program = $this->resolveMedicationProgramId();
        }
        // Device program stays null when intentionally omitted (Encounter based_on path).

        $medicationUnit = str_contains($kindLower, 'medication')
            ? ($validated['activityForm']['quantity_code'] ?? null)
            : null;

        $activityData = [
            'kind' => $validated['activityForm']['kind'],
            'quantity' => !empty($validated['activityForm']['quantity']) ? $validated['activityForm']['quantity'] : null,
            'quantity_system' => !empty($validated['activityForm']['quantity_system']) ? $validated['activityForm']['quantity_system'] : null,
            'quantity_code' => !empty($validated['activityForm']['quantity_code']) ? $validated['activityForm']['quantity_code'] : null,
            'daily_amount' => !empty($validated['activityForm']['daily_amount']) ? $validated['activityForm']['daily_amount'] : null,
            'daily_amount_system' => $medicationUnit ? 'MEDICATION_UNIT' : null,
            'daily_amount_code' => $medicationUnit,
            'description' => !empty($validated['activityForm']['description']) ? $validated['activityForm']['description'] : null,
            'product_reference' => !empty($validated['activityForm']['product_reference']) ? $validated['activityForm']['product_reference'] : null,
            'product_reference_type' => $this->activityForm['product_reference_type'] ?? null,
            'product_codeable_concept' => !empty($this->activityForm['product_codeable_concept']) ? $this->activityForm['product_codeable_concept'] : null,
            'program' => $program,
            'reason_code' => !empty($validated['activityForm']['reason_code']) ? $validated['activityForm']['reason_code'] : null,
            'reason_reference' => !empty($reasonReferences) ? $reasonReferences : null,
            'goal' => !empty($validated['activityForm']['goal'])
                ? [(string) $validated['activityForm']['goal']]
                : null,
            'scheduled_period_start' => $activityStart,
            'scheduled_period_end' => $activityEnd,
        ];

        if ($usesAlternativeSchedule) {
            if ($activityStart !== '' || $activityEnd !== '') {
                $this->addError('activityForm.scheduled_period_start', __('Збережено інший тип розкладу. Зміна типу розкладу потребує окремого редактора.'));

                return;
            }
            unset($activityData['scheduled_period_start'], $activityData['scheduled_period_end']);
        }

        if (!empty($this->activityForm['id'])) {
            $activityId = (int) $this->activityForm['id'];
            $repository->updateById($activityId, $activityData);
            Session::flash('success', __('care-plan.activity_updated'));
        } else {
            $activityData['care_plan_id'] = $this->carePlan->id;
            $activityData['author_id'] = Auth::user()?->activeDoctorEmployee()?->id;
            $activityData['status'] = CarePlanStatus::DRAFT->value;

            $created = $repository->create($activityData);
            $activityId = (int) $created->id;
            Session::flash('success', __('care-plan.activity_draft_saved'));
        }

        $this->activityForm['id'] = $activityId;
        $this->refreshCarePlan();

        // Close drawers
        $this->dispatch('close-drawers');

        if ($andSign) {
            $this->openSignatureModal('sign_activity', $activityId);
        }
    }

    public function searchServices(): void
    {
        if (empty($this->searchQuery)) {
            $this->searchResults = [];

            return;
        }

        try {
            $this->searchResults = ServiceSearch::search(
                trim($this->searchQuery),
                static fn (array $params): array => EHealth::service()->getMany($params)->getData(),
                $this->searchPage
            );
        } catch (Exception $e) {
            Log::error("Failed to search services: " . $e->getMessage());
            $this->searchResults = [];
        }
    }

    /**
     * Search the drug list of the selected program by the drug name and the additional filters.
     *
     * @return void
     */
    public function searchMedications(): void
    {
        $this->searchResults = [];

        $filters = array_filter([
            'innm_dosage_name' => trim($this->searchQuery),
            'innm_name' => trim($this->medicationFilters['innm_name'] ?? ''),
            'innm_dosage_form' => $this->medicationFilters['innm_dosage_form'] ?? '',
            'medication_code_atc' => $this->medicationFilters['medication_code_atc'] ?? '',
            'mr_blank_type' => $this->medicationFilters['mr_blank_type'] ?? '',
        ], filled(...));

        if ($filters === []) {
            return;
        }

        try {
            $this->searchResults = EHealth::drug()->getMany([
                ...$filters,
                'medical_program_id' => $this->resolveMedicationProgramId(),
                'page' => $this->searchPage,
                'page_size' => 15,
            ])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Failed to search medications');
        } catch (ValidationException $exception) {
            Log::error('Failed to search medications: ' . $exception->getMessage());
            Session::flash('error', __('care-plan.medication_search_failed'));
        }
    }

    /**
     * Clear the medication search with its additional filters and results.
     *
     * @return void
     */
    public function resetMedicationSearch(): void
    {
        $this->reset('medicationFilters');
        $this->searchQuery = '';
        $this->searchResults = [];
    }

    public function searchMedicalDevices(): void
    {
        $this->searchPage = 1;
        $this->loadMedicalDeviceSearchResults();
    }

    protected function loadMedicalDeviceSearchResults(): void
    {
        $programId = $this->resolveDeviceProgramId();

        try {
            $query = trim($this->searchQuery);
            $filters = [];
            if (filled($programId)) {
                $filters['medical_program_id'] = $programId;
            }

            $modelNumber = trim($this->deviceSearchModelNumber);
            if ($modelNumber !== '') {
                $filters['model_number'] = $modelNumber;
            }

            $uuidQuery = $this->normalizeDeviceUuidQuery($query);

            // Exact UUID search must never fall through to the full program catalog.
            if ($uuidQuery !== null) {
                $devices = $this->resolveDevicesByExactUuid($uuidQuery, $filters);
            } else {
                $devices = $this->fetchAllDeviceDefinitions($filters);
                if ($query !== '') {
                    $devices = $this->filterDevicesByQuery($devices, $query);
                }
            }

            $devices = $this->sortDeviceSearchResults($devices, $query);
            $guard = app(DeviceProgramParticipationGuard::class);
            $this->deviceSearchCatalog = array_values(array_filter(
                array_map(
                    fn (array $device): array => $this->compactDeviceForState($device),
                    $devices
                ),
                function (array $device) use ($guard, $programId, $uuidQuery): bool {
                    if ($uuidQuery !== null) {
                        return $this->deviceMatchesUuid($device, $uuidQuery);
                    }

                    // Without a program, only require an active device definition.
                    if (!filled($programId)) {
                        $isActive = $device['is_active'] ?? $device['isActive'] ?? true;

                        return filter_var($isActive, FILTER_VALIDATE_BOOLEAN);
                    }

                    return $guard->deviceAllowsCarePlanActivity($device, $programId);
                }
            ));

            $perPage = 20;
            $this->deviceSearchTotalEntries = count($this->deviceSearchCatalog);
            $this->deviceSearchTotalPages = max(1, (int) ceil($this->deviceSearchTotalEntries / $perPage));

            if ($this->searchPage > $this->deviceSearchTotalPages) {
                $this->searchPage = $this->deviceSearchTotalPages;
            }

            $this->paginateDeviceSearchResults();
        } catch (Exception $e) {
            Log::error('Failed to search medical devices: ' . $e->getMessage());
            $this->searchResults = [];
            $this->deviceSearchCatalog = [];
            $this->deviceSearchTotalEntries = 0;
            $this->deviceSearchTotalPages = 1;
        }
    }

    protected function paginateDeviceSearchResults(): void
    {
        $perPage = 20;
        $offset = ($this->searchPage - 1) * $perPage;
        $this->searchResults = array_slice($this->deviceSearchCatalog, $offset, $perPage);
    }

    protected function fetchAllDeviceDefinitions(array $filters): array
    {
        $pageSize = (int) config('ehealth.api.page_size', 300);
        $page = 1;
        $all = [];

        do {
            $response = EHealth::deviceDefinition()->getMany(array_merge($filters, [
                'page' => $page,
                'page_size' => $pageSize,
            ]));

            $all = array_merge($all, $response->getData());
            $page++;
            $hasMore = $response->isNotLast();
        } while ($hasMore && $page <= 50);

        $indexed = [];
        foreach ($all as $device) {
            $id = (string) ($device['id'] ?? $device['uuid'] ?? '');
            if ($id !== '') {
                $indexed[$id] = $device;
            }
        }

        return array_values($indexed);
    }

    protected function normalizeDeviceUuidQuery(string $query): ?string
    {
        $normalized = strtolower(trim($query));
        $normalized = trim($normalized, '{}');
        // Strip zero-width / BOM characters that often sneak in when pasting UUIDs.
        $normalized = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/', '', $normalized) ?? $normalized;

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $normalized) !== 1) {
            return null;
        }

        return $normalized;
    }

    /**
     * Resolve at most one device definition for an exact UUID search.
     *
     * @param  array<string, mixed>  $programFilters
     * @return list<array<string, mixed>>
     */
    protected function resolveDevicesByExactUuid(string $uuid, array $programFilters): array
    {
        $deviceById = $this->fetchDeviceDefinitionByUuid($uuid);
        if ($deviceById !== null) {
            return [$deviceById];
        }

        return $this->filterDevicesByUuid(
            $this->fetchAllDeviceDefinitions($programFilters),
            $uuid
        );
    }

    /**
     * @return list<string>
     */
    protected function extractDeviceUuids(array $device): array
    {
        $values = [];
        foreach (['id', 'uuid', 'external_id'] as $key) {
            $value = $device[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $values[] = $value;
            }
        }

        return array_values(array_unique($values));
    }

    protected function deviceMatchesUuid(array $device, string $uuid): bool
    {
        foreach ($this->extractDeviceUuids($device) as $candidate) {
            if (strcasecmp($candidate, $uuid) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $devices
     * @return list<array<string, mixed>>
     */
    protected function filterDevicesByUuid(array $devices, string $uuid): array
    {
        return array_values(array_filter(
            $devices,
            fn (array $device): bool => $this->deviceMatchesUuid($device, $uuid)
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function fetchDeviceDefinitionByUuid(string $uuid): ?array
    {
        try {
            $data = EHealth::deviceDefinition()->getById($uuid)->getData();
            if (!is_array($data) || $data === []) {
                return null;
            }

            if (isset($data['id']) || isset($data['uuid'])) {
                return $this->deviceMatchesUuid($data, $uuid) ? $data : null;
            }

            $first = $data[0] ?? null;
            if (is_array($first) && $this->deviceMatchesUuid($first, $uuid)) {
                return $first;
            }
        } catch (Throwable $exception) {
            Log::debug('Care plan device UUID lookup failed: ' . $exception->getMessage(), [
                'uuid' => $uuid,
            ]);
        }

        return null;
    }

    protected function filterDevicesByQuery(array $devices, string $query): array
    {
        $needle = mb_strtolower($query);

        return array_values(array_filter($devices, function (array $device) use ($needle): bool {
            $haystacks = array_merge(
                [
                    $this->resolveDeviceDisplayName($device),
                    (string) ($device['model_number'] ?? ''),
                ],
                $this->extractDeviceUuids($device),
            );

            foreach ($device['device_names'] ?? [] as $deviceName) {
                if (is_array($deviceName) && !empty($deviceName['name'])) {
                    $haystacks[] = (string) $deviceName['name'];
                }
            }

            foreach ($device['classification_types'] ?? [] as $classificationType) {
                if (is_array($classificationType)) {
                    $haystacks[] = (string) ($classificationType['name'] ?? '');
                    $haystacks[] = (string) ($classificationType['code'] ?? '');
                }
            }

            foreach ($haystacks as $haystack) {
                if ($haystack !== '' && mb_stripos($haystack, $needle) !== false) {
                    return true;
                }
            }

            return false;
        }));
    }

    protected function sortDeviceSearchResults(array $devices, string $query): array
    {
        usort($devices, function (array $left, array $right) use ($query): int {
            if ($query !== '') {
                $leftScore = $this->deviceSearchRelevanceScore($left, $query);
                $rightScore = $this->deviceSearchRelevanceScore($right, $query);

                if ($leftScore !== $rightScore) {
                    return $rightScore <=> $leftScore;
                }
            }

            return strcasecmp(
                $this->resolveDeviceDisplayName($left),
                $this->resolveDeviceDisplayName($right)
            );
        });

        return $devices;
    }

    protected function deviceSearchRelevanceScore(array $device, string $query): int
    {
        $needle = mb_strtolower($query);
        $name = mb_strtolower($this->resolveDeviceDisplayName($device));
        $modelNumber = mb_strtolower((string) ($device['model_number'] ?? ''));
        $uuids = array_map(strtolower(...), $this->extractDeviceUuids($device));

        if (in_array($needle, $uuids, true)) {
            return 1000;
        }

        if ($name === $needle || $modelNumber === $needle) {
            return 900;
        }

        if (str_starts_with($name, $needle) || str_starts_with($modelNumber, $needle)) {
            return 700;
        }

        if (mb_stripos($name, $needle) !== false) {
            return 500;
        }

        if (mb_stripos($modelNumber, $needle) !== false) {
            return 400;
        }

        return 100;
    }

    protected function enrichDeviceForDisplay(array $device): array
    {
        $device['display_name'] = $this->resolveDeviceDisplayName($device);
        $device['display_packaging'] = $this->formatDevicePackaging($device);
        $device['display_type'] = $this->resolveDeviceTypeName($device);
        $device['display_code'] = $this->resolveDeviceClassificationCode($device) ?? '-';
        $device['display_uuid'] = $this->extractDeviceUuids($device)[0] ?? '';

        return $device;
    }

    /**
     * Keep only fields needed for selection/form UI so Livewire snapshots stay small.
     *
     * @param  array<string, mixed>  $device
     * @return array<string, mixed>
     */
    protected function compactDeviceForState(array $device): array
    {
        $enriched = $this->enrichDeviceForDisplay($device);
        $id = (string) ($enriched['id'] ?? $enriched['uuid'] ?? $enriched['display_uuid'] ?? '');

        return [
            'id' => $id !== '' ? $id : null,
            'uuid' => (string) ($enriched['uuid'] ?? $id),
            'name' => $enriched['display_name'],
            'display_name' => $enriched['display_name'],
            'display_packaging' => $enriched['display_packaging'],
            'display_type' => $enriched['display_type'],
            'display_code' => $enriched['display_code'],
            'display_uuid' => $enriched['display_uuid'] !== '' ? $enriched['display_uuid'] : $id,
            'model_number' => $enriched['model_number'] ?? null,
            'packaging' => is_array($enriched['packaging'] ?? null) ? $enriched['packaging'] : null,
            'classification_types' => is_array($enriched['classification_types'] ?? null)
                ? $enriched['classification_types']
                : null,
            'device_names' => is_array($enriched['device_names'] ?? null) ? $enriched['device_names'] : null,
            'program_devices' => is_array($enriched['program_devices'] ?? null) ? $enriched['program_devices'] : null,
            'is_active' => $enriched['is_active'] ?? $enriched['isActive'] ?? true,
        ];
    }

    protected function resolveDeviceDisplayName(array $device): string
    {
        if (!empty($device['name']) && is_string($device['name'])) {
            return $device['name'];
        }

        $deviceNames = $device['device_names'] ?? [];
        if (is_array($deviceNames)) {
            foreach ($deviceNames as $deviceName) {
                if (is_array($deviceName) && !empty($deviceName['name'])) {
                    return (string) $deviceName['name'];
                }
            }
        }

        if (!empty($device['description']) && is_string($device['description'])) {
            return $device['description'];
        }

        return (string) ($device['model_number'] ?? $device['id'] ?? '');
    }

    protected function resolveDeviceTypeName(array $device): string
    {
        if (!empty($device['type_name'])) {
            return (string) $device['type_name'];
        }

        if (!empty($device['classification_type_name'])) {
            return (string) $device['classification_type_name'];
        }

        $names = collect($device['classification_types'] ?? [])
            ->map(fn (array $type): string => (string) ($type['name']
                ?? ($this->dictionaries[$type['system'] ?? ''][$type['code'] ?? ''] ?? ($type['code'] ?? ''))))
            ->filter()
            ->unique();

        return $names->isNotEmpty() ? $names->implode(', ') : '-';
    }

    protected function formatDevicePackaging(array $device): string
    {
        $packaging = $device['packaging'] ?? null;
        if (!is_array($packaging)) {
            if (is_string($device['package_description'] ?? null)) {
                return $device['package_description'];
            }

            return '-';
        }

        $type = (string) ($packaging['packaging_type'] ?? '');
        $unit = (string) ($packaging['packaging_unit'] ?? '');

        $parts = array_filter([
            $this->dictionaries['device_definition_packaging_type'][$type] ?? $type,
            isset($packaging['packaging_count']) ? (string) $packaging['packaging_count'] : null,
            $this->dictionaries['device_unit'][$this->normalizeDeviceUnitCode($unit)] ?? $unit,
        ]);

        return $parts !== [] ? implode(' ', $parts) : '-';
    }

    public function selectSearchedDevice(string $deviceId): void
    {
        $deviceId = strtolower(trim($deviceId));
        if ($deviceId === '') {
            return;
        }

        $product = collect($this->searchResults)
            ->first(fn (array $device): bool => $this->deviceMatchesUuid($device, $deviceId));

        if ($product === null) {
            $product = collect($this->deviceSearchCatalog)
                ->first(fn (array $device): bool => $this->deviceMatchesUuid($device, $deviceId));
        }

        // Catalog may be empty on the next Livewire request if the eHealth payload
        // was too large for the snapshot — always fall back to a fresh UUID lookup.
        if ($product === null) {
            $product = $this->fetchDeviceDefinitionByUuid($deviceId);
        }

        if (!is_array($product)) {
            Session::flash('error', __('care-plan.device_search_no_results', ['query' => $deviceId]));

            return;
        }

        $this->selectProduct($this->compactDeviceForState($product), 'device_request');
    }

    #[On('care-plan-service-selected')]
    public function selectCarePlanServiceFromCatalog(array $service): void
    {
        $this->authorizeCarePlanActivityWrite();
        $product = dictionary()->services()->flattened()
            ->firstWhere('id', $service['id'] ?? null);
        if ($product === null || !$product['request_allowed']) {
            Session::flash('error', __('care-plan.service_selection_unavailable'));

            return;
        }
        $this->resetValidation('activityForm.product_reference');
        $this->selectProduct($product, 'service_request');
    }

    public function selectProduct(array $product, string $kind): void
    {
        $this->selectedProduct = $kind === 'device_request'
            ? $this->compactDeviceForState($product)
            : $product;

        if ($kind !== 'device_request') {
            $this->activityForm['product_reference'] = $product['id'] ?? $product['uuid'] ?? $product['code'] ?? '';
        }

        if ($kind === 'service_request') {
            $this->activityForm['product_codeable_concept'] = '';
            $this->activityForm['product_reference_type'] = ($product['type'] ?? '') === 'service_group' || ($product['is_group'] ?? false) ? 'service_group' : 'service';
            $this->activityForm['quantity_system'] = 'SERVICE_UNIT';
            $this->activityForm['quantity_code'] = $this->activityForm['quantity_code'] ?: 'PIECE';
            $this->showServiceSearchDrawer = false;
            $this->showServiceDrawer = true;
        } elseif ($kind === 'medication_request') {
            $unit = $this->resolveMedicationDenumeratorUnit($product);
            $this->activityForm['quantity_system'] = 'MEDICATION_UNIT';
            $this->activityForm['quantity_code'] = $unit;
            $this->activityForm['daily_amount_system'] = 'MEDICATION_UNIT';
            $this->activityForm['daily_amount_code'] = $unit;
            $this->activityForm['program'] = $this->resolveMedicationProgramId();

            $packageQuantity = (float) ($product['packages'][0]['package_min_qty'] ?? 0);
            if ($packageQuantity <= 0) {
                $packageQuantity = (float) ($product['packages'][0]['package_qty'] ?? 0);
            }
            $this->activityForm['quantity'] = (string) ($packageQuantity > 0 ? $packageQuantity : 1);

            $this->showMedicationSearchDrawer = false;
            $this->showMedicationFormDrawer = true;
        } elseif ($kind === 'device_request') {
            $this->activityForm['quantity_system'] = 'device_unit';
            $packaging = $product['packaging'] ?? null;
            $packagingUnit = is_array($packaging) && !empty($packaging['packaging_unit'])
                ? (string) $packaging['packaging_unit']
                : 'piece';
            $this->activityForm['quantity_code'] = $this->normalizeDeviceUnitCode($packagingUnit);
            $this->activityForm['program'] = filled($this->selectedProgram) ? $this->selectedProgram : null;
            if (is_array($packaging) && !empty($packaging['packaging_count'])) {
                $this->activityForm['quantity'] = (int) $packaging['packaging_count'];
            }

            $this->applyDeviceProductFieldsFromSelection($this->selectedProduct);

            $programDevice = app(DeviceProgramParticipationGuard::class)
                ->resolveProgramDevice($this->selectedProduct, $this->activityForm['program'] ?: null);
            $maxDaily = isset($programDevice['max_daily_count']) ? (int) $programDevice['max_daily_count'] : null;
            $this->deviceSelectionWarning = $maxDaily !== null && $maxDaily > 0
                ? __('care-plan.device_max_daily_count_hint', ['count' => $maxDaily])
                : '';
            $this->showMedicalDeviceDrawer = false;
            $this->showMedicalDeviceSearchDrawer = false;
            $this->showMedicalDeviceFormDrawer = true;
        }
    }

    public function addLinkedGround(string $type, string $uuid): void
    {
        $exists = collect($this->linkedGrounds)->contains('uuid', $uuid);
        if ($exists) {
            return;
        }

        $name = 'Unknown Record';
        $date = '-';
        if ($type === 'Condition') {
            $item = collect($this->availableConditions)->firstWhere('uuid', $uuid);
            if ($item) {
                $name = $item['name'];
                $date = $item['date'];
            }
        } elseif ($type === 'DiagnosticReport') {
            $item = collect($this->availableReports)->firstWhere('uuid', $uuid);
            if ($item) {
                $name = $item['name'];
                $date = $item['date'];
            }
        } elseif ($type === 'Observation') {
            $item = collect($this->availableObservations)->firstWhere('uuid', $uuid);
            if ($item) {
                $name = $item['name'];
                $date = $item['date'];
            }
        }

        $this->linkedGrounds[] = [
            'type' => $type,
            'uuid' => $uuid,
            'name' => $name,
            'date' => $date,
        ];
    }

    public function removeLinkedGround(string $uuid): void
    {
        $this->linkedGrounds = collect($this->linkedGrounds)
            ->filter(fn ($g) => $g['uuid'] !== $uuid)
            ->values()
            ->toArray();
    }

    protected function validateActivityPeriodAgainstCarePlan(string $activityStart, string $activityEnd): ?string
    {
        if ($activityStart > $activityEnd) {
            return __('care-plan.activity_period_end_before_start');
        }

        $bounds = app(CarePlanRepository::class)->resolveEHealthPeriodBounds($this->carePlan);
        $planStart = $bounds['start'];
        $planEnd = $bounds['end'];

        if ($planStart) {
            $planStartDate = $planStart->copy()->setTimezone(config('app.timezone', 'Europe/Kyiv'))->format('Y-m-d');
            if ($activityStart < $planStartDate) {
                return __('care-plan.activity_period_before_plan_start');
            }
        } elseif ($this->carePlan->period_start) {
            $planStartDate = $this->carePlan->period_start->format('Y-m-d');
            if ($activityStart < $planStartDate) {
                return __('care-plan.activity_period_before_plan_start');
            }
        }

        if ($planEnd) {
            $planEndDate = $planEnd->copy()->setTimezone(config('app.timezone', 'Europe/Kyiv'))->format('Y-m-d');
            if ($activityEnd > $planEndDate) {
                return __('care-plan.activity_period_after_plan_end');
            }
        } elseif ($this->carePlan->period_end) {
            $planEndDate = $this->carePlan->period_end->format('Y-m-d');
            if ($activityEnd > $planEndDate) {
                return __('care-plan.activity_period_after_plan_end');
            }
        }

        return null;
    }

    protected function ensureCarePlanEffectivePeriodSynced(CarePlanRepository $repository): void
    {
        $this->carePlan = Repository::carePlan()->findById($this->carePlan->id);

        if ($this->carePlan->effectivePeriod && $repository->resolveEHealthPeriodBounds($this->carePlan)['start']) {
            return;
        }

        try {
            $planData = $this->fetchCarePlanDetails($this->carePlan->person->uuid, $this->carePlan->uuid);
            $this->synchronizeResources(['data' => [$planData]], $this->carePlan->personId, (int) legalEntity()->id);
            $this->carePlan = $repository->findById($this->carePlan->id);
        } catch (Exception $e) {
            Log::warning('CarePlanShow: failed to sync effective period before activity sign: ' . $e->getMessage());
        }
    }

    protected function resolveMedicationDenumeratorUnit(array $product): string
    {
        $ingredients = $product['ingredients'] ?? [];
        if (is_array($ingredients)) {
            foreach ($ingredients as $ingredient) {
                $unit = $ingredient['dosage']['denumerator_unit'] ?? null;
                if (!empty($unit)) {
                    return (string) $unit;
                }
            }
        }

        return (string) ($product['innm_dosage_form'] ?? 'PIECE');
    }

    protected function syncDeviceProductReferenceFromSelection(): void
    {
        if (empty($this->selectedProduct)) {
            return;
        }

        $kindLower = strtolower($this->activityForm['kind'] ?? '');
        if (!str_contains($kindLower, 'device')) {
            return;
        }

        $this->applyDeviceProductFieldsFromSelection($this->selectedProduct);
    }

    protected function applyDeviceProductFieldsFromSelection(array $product): void
    {
        $programId = $this->resolveDeviceProgramId();
        $allowedTypes = $this->resolveDeviceRequestAllowedCodeTypes($programId);
        $allowsDeviceDefinition = in_array('DEVICE_DEFINITION', $allowedTypes, true);
        $allowsClassification = in_array('CLASSIFICATION_TYPE', $allowedTypes, true);

        $deviceId = (string) ($product['id'] ?? $product['uuid'] ?? '');
        $classificationCode = $this->resolveDeviceClassificationCode($product);

        if ($allowsDeviceDefinition && $deviceId !== '') {
            $this->activityForm['product_reference'] = $deviceId;
            $this->activityForm['product_codeable_concept'] = '';

            return;
        }

        if ($allowsClassification && $classificationCode !== null && $classificationCode !== '') {
            $this->activityForm['product_codeable_concept'] = $classificationCode;
            $this->activityForm['product_reference'] = '';

            return;
        }

        // Program settings missing/unknown: prefer device definition UUID alone.
        if ($deviceId !== '') {
            $this->activityForm['product_reference'] = $deviceId;
            $this->activityForm['product_codeable_concept'] = '';

            return;
        }

        if ($classificationCode !== null && $classificationCode !== '') {
            $this->activityForm['product_codeable_concept'] = $classificationCode;
            $this->activityForm['product_reference'] = '';
        }
    }

    protected function resolveMedicationProgramId(): ?string
    {
        return MedicationProgramPicker::resolve($this->selectedProgram);
    }

    protected function resolveDeviceProgramId(): ?string
    {
        // Empty means an intentional device request without medical program.
        // Do not auto-pick a default — that would block Encounter Package based_on.
        return filled($this->selectedProgram) ? $this->selectedProgram : null;
    }

    protected function basicDictionaryCodes(BasicDictionaryCollection $basics, array $names): array
    {
        foreach ($names as $name) {
            try {
                return $basics->byName($name)->asCodeDescription()->toArray();
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return [];
    }

    protected function resetActivitySelectionState(string $kind): void
    {
        $this->searchQuery = '';
        $this->searchResults = [];
        $this->searchPage = 1;
        $this->deviceSearchTotalPages = 1;
        $this->deviceSearchTotalEntries = 0;
        $this->deviceSearchModelNumber = '';
        $this->deviceSearchCatalog = [];
        $this->reset('medicationFilters');
        $this->selectedProduct = null;
        $this->linkedGrounds = [];
        $this->deviceSelectionWarning = '';
        $this->selectedProgram = '';

        $kindLower = strtolower($kind);
        $this->selectedProgram = match (true) {
            str_contains($kindLower, 'medication') => $this->resolveMedicationProgramId() ?? '',
            // Device program starts empty so the user can choose one or leave none.
            str_contains($kindLower, 'device') => '',
            default => '',
        };
    }

    protected function resolveDeviceClassificationCode(array $device): ?string
    {
        if (!empty($device['classification_type_code'])) {
            return (string) $device['classification_type_code'];
        }

        if (!empty($device['code']) && !preg_match('/^[0-9a-f]{8}-/i', (string) $device['code'])) {
            return (string) $device['code'];
        }

        $classificationTypes = $device['classification_types'] ?? [];
        if (is_array($classificationTypes) && !empty($classificationTypes[0]['code'])) {
            return (string) $classificationTypes[0]['code'];
        }

        return null;
    }

    protected function normalizeDeviceUnitCode(string $code): string
    {
        $code = trim($code);
        if ($code === '') {
            return $code;
        }

        $dictionary = $this->dictionaries['device_unit'] ?? [];
        if (is_array($dictionary) && $dictionary !== []) {
            foreach (array_keys($dictionary) as $key) {
                if (strcasecmp((string) $key, $code) === 0) {
                    return (string) $key;
                }
            }
        }

        return strtolower($code);
    }

    protected function resolveDeviceRequestAllowedCodeTypes(?string $programId): array
    {
        if (empty($programId)) {
            return [];
        }

        try {
            $program = dictionary()->medicalPrograms()->firstWhere('id', $programId);
            $types = $program['medical_program_settings']['device_request_allowed_code_types'] ?? [];

            return is_array($types) ? $types : [];
        } catch (Exception) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function resolveMedicalProgramPayload(?string $programId): ?array
    {
        if ($programId === null || $programId === '') {
            return null;
        }

        foreach ([
            $this->dictionaries['medical_programs'][$programId] ?? null,
            $this->dictionaries['medical_programs_medication'][$programId] ?? null,
            $this->dictionaries['medical_programs_device'][$programId] ?? null,
        ] as $candidate) {
            // UI dictionaries often store id => name (string); only accept full program payloads.
            if (is_array($candidate) && (isset($candidate['medical_program_settings']) || isset($candidate['id']))) {
                return $candidate;
            }
        }

        try {
            $program = dictionary()->medicalPrograms()->firstWhere('id', $programId);
            if (is_array($program) && $program !== []) {
                return $program;
            }
        } catch (Throwable) {
            // Dictionary unavailable in some test contexts.
        }

        return null;
    }

    protected function getDeviceSignReadinessWarning(CarePlanActivity $activity): ?string
    {
        if (!str_contains(strtolower((string) $activity->kind), 'device')) {
            return null;
        }

        $assessment = app(DeviceProgramParticipationGuard::class)
            ->assess($this->carePlan, $activity, legalEntity());

        if ($assessment->warnings !== []) {
            $this->deviceParticipationWarning = implode(' ', $assessment->warnings);
        }

        return $assessment->blockingMessage();
    }
}
