<?php

declare(strict_types=1);

namespace App\Livewire\Procedure;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\JobStatus;
use App\Enums\Person\ProcedureStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\ProcedureSync;
use App\Livewire\Person\Records\BasePatientComponent;
use App\Livewire\Procedure\Forms\ProcedureCancellationForm as Form;
use App\Models\Declaration;
use App\Models\Employee\Employee;
use App\Models\Equipment;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Device;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Repositories\MedicalEvents\Repository;
use App\Services\MedicalEvents\Fhir;
use App\Services\MedicalEvents\FhirResource;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\HandlesSyncBatch;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Throwable;

class ProcedureIndex extends BasePatientComponent
{
    use BatchLegalEntityQueries;
    use HandlesSyncBatch;
    use WithFileUploads;
    use WithPagination;

    public Form $form;

    public bool $showCancellationModal = false;

    public bool $showSignatureModal = false;

    public ?string $procedureUuid = null;

    public bool $showAdditionalParams = false;

    public array $episodes = [];

    public array $usedReferences = [];

    public array $basedOnRequests = [];

    protected array $services = [];

    protected array $serviceCodes = [];

    public array $encounters = [];

    public array $originEpisodes = [];

    public array $devices = [];

    #[Url(as: 'category', except: '')]
    public string $filterCategory = '';

    #[Url(as: 'status', except: '')]
    public string $filterStatus = '';

    #[Url(as: 'episode', except: '')]
    public string $filterEpisodeId = '';

    #[Url(as: 'used_reference', except: '')]
    public string $filterUsedReferenceId = '';

    #[Url(as: 'based_on', except: '')]
    public string $filterBasedOn = '';

    #[Url(as: 'code', except: '')]
    public string $filterCode = '';

    #[Url(as: 'encounter', except: '')]
    public string $filterEncounterId = '';

    #[Url(as: 'origin_episode', except: '')]
    public string $filterOriginEpisodeId = '';

    #[Url(as: 'device', except: '')]
    public string $filterDeviceId = '';

    /**
     * Validated filters of the active eHealth search, used for every page of its results.
     *
     * @var array
     */
    #[Locked]
    public array $appliedFilters = [];

    public string $syncStatus = '';

    protected array $dictionaryNames = [
        'eHealth/procedure_status_reasons',
        'eHealth/procedure_categories',
        'eHealth/procedure_outcomes',
        'eHealth/report_origins',
        'eHealth/assistive_products',
    ];

    protected function getSyncStatus(string $entityType): ?string
    {
        return $this->syncStatus ?: null;
    }

    protected function getBatchName(string $entityType): string
    {
        return ProcedureSync::BATCH_NAME;
    }

    protected function getJobClass(string $entityType): string
    {
        return ProcedureSync::class;
    }

    protected function getEntityConstant(string $entityType): string
    {
        return LegalEntity::ENTITY_PROCEDURE;
    }

    protected function onSyncStatusChanged(string $entityType, JobStatus $status): void
    {
        $this->syncStatus = $status->value;
    }

    protected function initializeComponent(): void
    {
        $this->getDictionary();

        $this->syncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_PROCEDURE) ?? '';

        $this->loadFilterOptions();

        if ($this->isEHealthSearch) {
            $this->isEHealthSearch = false;
            $this->applySearchFilters();
        }
    }

    /**
     * Whether the user has access to all the patient's procedures: an active declaration (ABAC rule 1) or an active
     * approval on the patient's data (ABAC rule 4).
     *
     * @return bool
     */
    #[Computed]
    public function hasPatientAccess(): bool
    {
        return Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            || Approval::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists();
    }

    /**
     * Procedures for the current page, either from the eHealth search or from the local database.
     *
     * @return LengthAwarePaginator
     */
    #[Computed]
    public function paginatedProcedures(): LengthAwarePaginator
    {
        return $this->isEHealthSearch
            ? $this->searchProceduresFromEHealth()
            : $this->paginateLocalProcedures();
    }

    public function search(): void
    {
        $this->applySearchFilters();
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset([
            'filterCategory',
            'filterStatus',
            'filterEpisodeId',
            'filterUsedReferenceId',
            'filterBasedOn',
            'filterCode',
            'filterEncounterId',
            'filterOriginEpisodeId',
            'filterDeviceId',
            'isEHealthSearch',
            'appliedFilters',
        ]);

        $this->resetValidation();
        $this->resetPage();
    }

    public function sync(): void
    {
        if ($this->cannotStartSync('procedure')) {
            return;
        }

        if ($this->shouldResumeSync('procedure') && $this->handleResumeLogic('procedure')) {
            return;
        }

        try {
            $response = EHealth::procedure()->getBySearchParams(
                $this->uuid,
                $this->hasPatientAccess ? [] : ['managing_organization_id' => legalEntity()->uuid],
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing procedure');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::procedure()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing procedure');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages('procedure');
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_PROCEDURE);
            Session::flash('success', __('procedures.messages.synced_successfully'));
        }

        $this->loadFilterOptions();

        $this->isEHealthSearch = false;
        $this->resetPage();
    }

    public function openProcedureView(string $procedureUuid): void
    {
        $procedure = $this->findProcedureForAction($procedureUuid);

        if (!$procedure) {
            return;
        }

        if ($this->prepersonId !== null) {
            $this->redirectRoute(
                'prepersons.procedure.view',
                [legalEntity(), 'preperson' => $this->prepersonId, 'procedure' => $procedure->id],
                navigate: true,
            );

            return;
        }

        $this->redirectRoute(
            'procedure.view',
            [legalEntity(), 'person' => $this->personId, 'procedure' => $procedure->id],
            navigate: true,
        );
    }

    public function openProcedureCancellation(string $procedureUuid): void
    {
        $procedure = $this->findProcedureForAction($procedureUuid);

        if (!$procedure) {
            return;
        }

        if ($message = $this->getCancellationForbiddenMessage($procedure)) {
            Session::flash('error', $message);

            return;
        }

        $this->resetCancellationState();

        $this->procedureUuid = $procedure->uuid;
        $this->showCancellationModal = true;
    }

    public function closeProcedureCancellationModal(): void
    {
        $this->resetCancellationState();
    }

    public function proceedToSignature(): void
    {
        if ($this->procedureUuid === null) {
            Session::flash('error', __('procedures.messages.not_found'));

            return;
        }

        $procedure = Repository::procedure()->findByUuid($this->procedureUuid);

        if ($message = $this->getCancellationForbiddenMessage($procedure)) {
            $this->resetCancellationState();
            Session::flash('error', $message);

            return;
        }

        $this->form->explanatoryLetter = filled($this->form->explanatoryLetter)
            ? $this->form->explanatoryLetter
            : null;

        try {
            $this->form->validate($this->form->cancellationRules());
        } catch (ValidationException $exception) {
            $this->showCancellationModal = true;
            $this->showSignatureModal = false;

            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $this->showCancellationModal = false;
        $this->showSignatureModal = true;
    }

    public function cancelSelectedProcedure(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        if ($this->procedureUuid === null) {
            Session::flash('error', __('procedures.messages.not_found'));

            return;
        }

        try {
            $validated = $this->form->validate([
                ...$this->form->cancellationRules(),
                ...$this->form->signingRules(),
            ]);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $procedure = Repository::procedure()->findByUuid($this->procedureUuid);

        if ($message = $this->getCancellationForbiddenMessage($procedure)) {
            $this->showSignatureModal = false;
            Session::flash('error', $message);

            return;
        }

        $explanatoryLetter = $validated['explanatoryLetter'] ?? null;

        try {
            $signedPayload = $this->buildCancellationPackage(
                $procedure,
                $validated['statusReason'],
                $explanatoryLetter,
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle(
                'Error while building procedure cancellation package',
                __('procedures.messages.cancel_package_prepare_error'),
            );

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                $signedPayload,
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException $exception) {
            // Signing fields are kept, so after a failed signature the KNEDP and key do not have to be chosen again
            $exception->handle('Error while signing procedure cancellation package');

            return;
        }

        $statusReason = FhirResource::make()
            ->coding('eHealth/procedure_status_reasons', $validated['statusReason'])
            ->toCodeableConcept(
                data_get($this->dictionaries, 'eHealth/procedure_status_reasons.' . $validated['statusReason'], ''),
            );

        try {
            EHealth::procedure()->cancel($this->uuid, $procedure->uuid, [
                'signed_data' => $signedContent,
                'signed_data_encoding' => 'base64',
            ]);

            Repository::procedure()->markAsEnteredInError(
                $procedure,
                $statusReason,
                $explanatoryLetter,
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle(
                'Error while sending procedure cancellation package',
                __('procedures.messages.cancel_package_request_error'),
            );

            return;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Error while saving procedure cancellation status',
                __('procedures.messages.cancel_package_save_error'),
            );

            return;
        }

        $this->resetCancellationState();

        Session::flash('success', __('procedures.messages.cancel_request_sent'));
    }

    private function findProcedureForAction(string $procedureUuid): ?Procedure
    {
        if (blank($procedureUuid)) {
            Session::flash('error', __('procedures.messages.not_found'));

            return null;
        }

        try {
            return Repository::procedure()->findByUuid($procedureUuid);
        } catch (ModelNotFoundException) {
            Session::flash('error', __('procedures.messages.not_found_in_db'));

            return null;
        }
    }

    private function getCancellationForbiddenMessage(Procedure $procedure): ?string
    {
        if ($procedure->status === ProcedureStatus::ENTERED_IN_ERROR->value) {
            return __('procedures.messages.already_entered_in_error');
        }

        if ($procedure->encounter_id !== null) {
            return __('procedures.messages.with_encounter_cannot_be_cancelled_separately');
        }

        if (Auth::user()?->cannot('cancel', $procedure)) {
            return __('procedures.policy.cancel');
        }

        return null;
    }

    private function buildCancellationPackage(
        Procedure $procedure,
        string $statusReason,
        ?string $explanatoryLetter,
    ): array {
        $procedureRaw = EHealth::procedure()
            ->getById($this->uuid, $procedure->uuid)
            ->getData();

        return Fhir::procedure()->toCancellationPackage(
            $procedureRaw,
            $statusReason,
            $explanatoryLetter,
            data_get($this->dictionaries, 'eHealth/procedure_status_reasons.' . $statusReason),
        );
    }

    private function resetCancellationState(): void
    {
        $this->showCancellationModal = false;
        $this->showSignatureModal = false;
        $this->procedureUuid = null;
        $this->form->resetCancellationFields();

        $this->resetErrorBag();
        $this->resetValidation();
    }

    /**
     * Paginate locally stored (synced) procedures straight from the database.
     *
     * @return LengthAwarePaginator
     */
    protected function paginateLocalProcedures(): LengthAwarePaginator
    {
        $paginator = Procedure::readableFor($this->patient(), $this->hasPatientAccess)
            ->notInDraftEncounter($this->patient())
            ->withAllRelations()
            ->latest()
            ->paginate(config('pagination.per_page'));

        $paginator->setCollection(
            $paginator->getCollection()
                ->map(static function (Procedure $procedure): array {
                    $data = Arr::toCamelCase($procedure->toArray());
                    $data['createdAt'] = $procedure->created_at?->toDateTimeString();

                    return $data;
                }),
        );

        return $paginator;
    }

    /**
     * Fetch a single page of procedures from the eHealth API for the active search filters.
     *
     * @return LengthAwarePaginator
     */
    protected function searchProceduresFromEHealth(): LengthAwarePaginator
    {
        $perPage = config('pagination.per_page');
        $page = $this->getPage();

        try {
            $response = EHealth::procedure()->getBySearchParams($this->uuid, $this->buildSearchParams());

            $procedures = collect(Arr::toCamelCase($response->validate()));

            $performerUuids = $procedures
                ->pluck('performer.0.identifier.value')
                ->filter()
                ->unique()
                ->all();

            $employeeNames = Employee::query()
                ->whereIn('uuid', $performerUuids)
                ->with('party:id,last_name,first_name,second_name')
                ->get(['uuid', 'party_id'])
                ->mapWithKeys(static fn(Employee $employee): array => [
                    $employee->uuid => $employee->fullName,
                ])
                ->filter();

            $procedures = $procedures->map(static function (array $procedure) use ($employeeNames): array {
                $performer = data_get($procedure, 'performer.0');

                if ($performer !== null) {
                    $performerUuid = data_get($performer, 'identifier.value');

                    if ($performerUuid && empty($performer['displayValue']) && isset($employeeNames[$performerUuid])) {
                        $performer['displayValue'] = $employeeNames[$performerUuid];
                    }

                    $procedure['performer'] = $performer;
                }

                return $procedure;
            });

            $total = $response->getPaging()['total_entries'];
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while loading procedures');
            $procedures = [];
            $total = 0;
        }

        return new LengthAwarePaginator(collect($procedures), $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    /**
     * Load the dropdown options the user can filter procedures by.
     *
     * @return void
     */
    private function loadFilterOptions(): void
    {
        $this->episodes = Repository::episode()->getByPersonId($this->patient());
        $this->originEpisodes = $this->episodes;

        $this->encounters = Repository::encounter()->getByPersonId($this->patient());

        $this->getUsedReferencesFromDb();

        $this->getBasedOnFromDb();

        $this->getDevicesFromDb();
    }

    /**
     * Build the service options for the code combobox, limited to the picked category when there is one.
     *
     * @return void
     */
    private function getServices(): void
    {
        $services = collect(dictionary()->services()->flattened()->toArray());

        $this->serviceCodes = $services
            ->filter(static fn(array $service): bool => !empty($service['id']) && !empty($service['code']))
            ->mapWithKeys(static fn(array $service): array => [$service['id'] => $service['code']])
            ->toArray();

        $this->services = $services
            ->map(static function (array $service): ?array {
                $serviceId = data_get($service, 'id');

                if (!$serviceId) {
                    return null;
                }

                $serviceCode = data_get($service, 'code');
                $serviceName = data_get($service, 'name') ?: $serviceId;

                return [
                    'id' => $serviceId,
                    'name' => $serviceCode
                        ? $serviceCode . ' | ' . $serviceName
                        : $serviceName,
                    'category' => $service['category'] ?? null,
                ];
            })
            ->filter()
            ->unique('id')
            ->sortBy('name')
            ->values()
            ->toArray();
    }

    /**
     * Build the used reference options, labelled by the equipment name when it is known locally.
     *
     * @return void
     */
    private function getUsedReferencesFromDb(): void
    {
        $usedReferences = Procedure::with('usedReferences')
            ->forPatient($this->patient())
            ->get()
            ->flatMap(static fn(Procedure $procedure) => $procedure->usedReferences);

        $equipmentNames = Equipment::with('names')
            ->whereIn('uuid', $usedReferences->pluck('value'))
            ->get()
            ->pluck('names.0.name', 'uuid');

        $this->usedReferences = $usedReferences
            ->filter(static fn(?Identifier $identifier): bool => (bool) $identifier?->value)
            ->map(static fn(Identifier $identifier): array => [
                'uuid' => $identifier->value,
                'name' => ($equipmentNames[$identifier->value] ?? $identifier->displayValue ?? '-')
                    . ' | ' . $identifier->value,
            ])
            ->unique('uuid')
            ->sortBy('name')
            ->values()
            ->toArray();
    }

    /**
     * Build the service request options out of the referrals the stored procedures were based on.
     *
     * @return void
     */
    private function getBasedOnFromDb(): void
    {
        $this->basedOnRequests = Procedure::with('basedOn')
            ->forPatient($this->patient())
            ->get()
            ->pluck('basedOn')
            ->filter(static fn(?Identifier $basedOn): bool => (bool) $basedOn?->value)
            ->map(static fn(Identifier $basedOn): array => [
                'uuid' => $basedOn->value,
                'name' => $basedOn->displayValue ?: $basedOn->value,
            ])
            ->unique('uuid')
            ->sortBy('name')
            ->values()
            ->toArray();
    }

    /**
     * Build the device options out of the devices stored for the patient.
     *
     * @return void
     */
    private function getDevicesFromDb(): void
    {
        $this->devices = Device::forPatient($this->patient())
            ->with('names')
            ->recentlyUpdatedFirst()
            ->get(['id', 'uuid'])
            ->map(static fn(Device $device): array => [
                'uuid' => $device->uuid,
                'name' => $device->names->first()?->value ?? $device->uuid,
            ])
            ->toArray();
    }

    private function buildSearchParams(): array
    {
        return array_filter([
            ...$this->appliedFilters,
            'managing_organization_id' => $this->hasPatientAccess ? null : legalEntity()->uuid,
            'page' => $this->getPage(),
            'page_size' => config('pagination.per_page'),
        ], static fn(mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * Validate the search filters and keep them for every page of the eHealth search.
     *
     * @return void
     */
    protected function applySearchFilters(): void
    {
        $this->validate($this->filterValidationRules());

        $this->appliedFilters = array_filter([
            'episode_id' => $this->filterEpisodeId ?: null,
            'status' => $this->filterStatus ?: null,
            'used_reference_id' => $this->filterUsedReferenceId ?: null,
            'based_on' => $this->filterBasedOn ?: null,
            'code' => $this->filterCode ?: null,
            'encounter_id' => $this->filterEncounterId ?: null,
            'origin_episode_id' => $this->filterOriginEpisodeId ?: null,
            'device_id' => $this->filterDeviceId ?: null,
        ]);

        $this->isEHealthSearch = true;
    }

    protected function filterValidationRules(): array
    {
        return [
            'filterCategory' => ['nullable', 'string', 'max:255'],
            'filterStatus' => [
                'nullable',
                Rule::in(ProcedureStatus::values()),
                Rule::notIn([ProcedureStatus::DRAFT->value]),
            ],
            'filterEpisodeId' => ['nullable', 'uuid'],
            'filterUsedReferenceId' => ['nullable', 'uuid'],
            'filterBasedOn' => ['nullable', 'uuid'],
            'filterCode' => ['nullable', 'uuid'],
            'filterEncounterId' => ['nullable', 'uuid'],
            'filterOriginEpisodeId' => ['nullable', 'uuid'],
            'filterDeviceId' => ['nullable', 'uuid'],
        ];
    }

    /**
     * Name the filter fields the way they are labeled for the user.
     *
     * @return array
     */
    protected function validationAttributes(): array
    {
        return [
            'filterCategory' => __('procedures.category'),
            'filterCode' => __('procedures.code'),
            'filterStatus' => __('forms.status.label'),
            'filterEpisodeId' => __('procedures.episode_id'),
            'filterEncounterId' => __('procedures.encounter_id'),
            'filterOriginEpisodeId' => __('procedures.origin_episode_id'),
            'filterBasedOn' => __('procedures.based_on'),
            'filterUsedReferenceId' => __('procedures.used_reference_id'),
            'filterDeviceId' => __('procedures.device_id'),
        ];
    }

    public function render(): View
    {
        // Keep the service dictionary out of Livewire's serialized request payload.
        $this->getServices();

        return view('livewire.procedure.procedures', [
            'services' => $this->services,
            'serviceCodes' => $this->serviceCodes,
        ]);
    }
}
