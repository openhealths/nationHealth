<?php

declare(strict_types=1);

namespace App\Livewire\DeviceDispense;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\DeviceDispense\Status;
use App\Enums\JobStatus;
use App\Enums\MedicalProgram\Type;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\DeviceDispenseSync;
use App\Livewire\DeviceDispense\Forms\DeviceDispenseCancellationForm;
use App\Livewire\EncounterPackage\Forms\EncounterCancellationForm;
use App\Livewire\Person\Records\BasePatientComponent;
use App\Models\CarePlanActivity;
use App\Models\Declaration;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Device;
use App\Models\MedicalEvents\Sql\DeviceDispense;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Repositories\MedicalEvents\Repository;
use App\Rules\InDictionary;
use App\Services\MedicalEvents\FhirResource;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\HandlesEncounterCancellation;
use App\Traits\HandlesSyncBatch;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use Throwable;

class DeviceDispenses extends BasePatientComponent
{
    use BatchLegalEntityQueries;
    use HandlesEncounterCancellation;
    use HandlesSyncBatch;
    use WithPagination;

    public DeviceDispenseCancellationForm $form;

    #[Url(as: 'device', except: '')]
    public string $filterDeviceId = '';

    #[Url(as: 'device_code', except: '')]
    public string $filterDeviceCode = '';

    #[Url(as: 'encounter', except: '')]
    public string $filterEncounterId = '';

    #[Url(as: 'status', except: '')]
    public string $filterStatus = '';

    #[Url(as: 'context_episode', except: '')]
    public string $filterEpisodeId = '';

    #[Url(as: 'performer_legal_entity', except: '')]
    public string $filterOrganization = '';

    #[Url(as: 'performer', except: '')]
    public string $filterPractitioner = '';

    #[Url(as: 'part_of', except: '')]
    public string $filterProcedureId = '';

    #[Url(as: 'based_on', except: '')]
    public string $filterBasedOnId = '';

    #[Url(as: 'location', except: '')]
    public string $filterLocationId = '';

    #[Url(as: 'program', except: '')]
    public string $filterProgramId = '';

    #[Url(as: 'origin_episode', except: '')]
    public string $filterRelatedEpisodeId = '';

    #[Url(as: 'when_handed_over_from', except: '')]
    public string $filterDispenseDateFrom = '';

    #[Url(as: 'when_handed_over_to', except: '')]
    public string $filterDispenseDateTo = '';

    #[Url(as: 'inserted_at_from', except: '')]
    public string $filterCreatedAtFrom = '';

    #[Url(as: 'inserted_at_to', except: '')]
    public string $filterCreatedAtTo = '';

    /**
     * Validated filters of the active eHealth search, used for every page of its results.
     *
     * @var array
     */
    #[Locked]
    public array $appliedFilters = [];

    public string $syncStatus = '';

    public array $practitioners = [];
    public array $devices = [];
    public array $deviceTypes = [];
    public array $encounters = [];
    public array $episodes = [];
    public array $organizations = [];
    public array $procedures = [];
    public array $deviceRequests = [];
    public array $divisions = [];
    public array $programs = [];
    public array $relatedEpisodes = [];

    public bool $showAdditionalParams = false;

    protected array $dictionaryNames = [
        'device_definition_classification_type',
        'eHealth/cancellation_reasons',
        'device_dispense_mark_in_error_reasons',
    ];

    protected function getSyncStatus(string $entityType): ?string
    {
        return $this->syncStatus ?: null;
    }

    protected function getBatchName(string $entityType): string
    {
        return DeviceDispenseSync::BATCH_NAME;
    }

    protected function getJobClass(string $entityType): string
    {
        return DeviceDispenseSync::class;
    }

    protected function getEntityConstant(string $entityType): string
    {
        return LegalEntity::ENTITY_DEVICE_DISPENSE;
    }

    protected function onSyncStatusChanged(string $entityType, JobStatus $status): void
    {
        $this->syncStatus = $status->value;
    }

    protected function initializeComponent(): void
    {
        $this->getDictionary();

        $this->dictionaries['eHealth/assistive_devices'] = dictionary()
            ->basics()
            ->byName('eHealth/assistive_devices', false)
            ->flattenedChildValues()
            ->toArray();

        $this->syncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_DEVICE_DISPENSE) ?? '';

        $this->loadFilterOptions();

        if ($this->isEHealthSearch) {
            $this->isEHealthSearch = false;
            $this->applySearchFilters();
        }
    }

    /**
     * Whether the user has access to all the patient's device dispenses: an active declaration (ABAC rule 1) or an
     * active approval on the patient's data (ABAC rule 4).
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
     * Device dispenses for the current page, either from eHealth search or from the local database.
     *
     * @return LengthAwarePaginator
     */
    #[Computed]
    public function paginatedDeviceDispenses(): LengthAwarePaginator
    {
        return $this->isEHealthSearch ? $this->searchDeviceDispensesFromEHealth() : $this->paginateLocalDeviceDispenses();
    }

    public function search(): void
    {
        $this->applySearchFilters();
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset([
            'filterDeviceId',
            'filterDeviceCode',
            'filterEncounterId',
            'filterStatus',
            'filterEpisodeId',
            'filterOrganization',
            'filterPractitioner',
            'filterProcedureId',
            'filterBasedOnId',
            'filterLocationId',
            'filterProgramId',
            'filterRelatedEpisodeId',
            'filterDispenseDateFrom',
            'filterDispenseDateTo',
            'filterCreatedAtFrom',
            'filterCreatedAtTo',
            'isEHealthSearch',
            'appliedFilters',
        ]);

        $this->resetValidation();
        $this->resetPage();
    }

    public function openDeviceDispenseView(string $deviceDispenseUuid): void
    {
        if (!Auth::user()->can('viewAny', DeviceDispense::class)) {
            Session::flash('error', __('device-dispenses.policy.view'));

            return;
        }

        validator(['uuid' => $deviceDispenseUuid], ['uuid' => ['required', 'uuid']])->validate();

        $repository = Repository::deviceDispense();
        $deviceDispense = $repository->findForPatientByUuid($this->patient(), $deviceDispenseUuid);

        if ($deviceDispense === null) {
            try {
                $response = EHealth::deviceDispense()->getById($this->uuid, $deviceDispenseUuid);
                $validatedData = $response->validate();
                abort_unless($validatedData['uuid'] === $deviceDispenseUuid, 404);
                $repository->sync($this->patient(), [$validatedData]);
            } catch (EHealthException|EHealthConnectionException $exception) {
                $exception->handle('Error while loading the device dispense');

                return;
            } catch (Throwable $exception) {
                $this->handleDatabaseErrors($exception, 'Error while storing the device dispense');

                return;
            }

            $deviceDispense = $repository->findForPatientByUuid($this->patient(), $deviceDispenseUuid);
        }

        abort_if($deviceDispense === null, 404);

        if (Auth::user()->cannot('view', [$deviceDispense, $this->patient()])) {
            Session::flash('error', __('device-dispenses.policy.view'));

            return;
        }

        if ($this->prepersonId !== null) {
            $this->redirectRoute(
                'prepersons.device-dispenses.view',
                [
                    legalEntity(),
                    'preperson' => $this->prepersonId,
                    'deviceDispense' => $deviceDispense->id,
                ],
                navigate: true,
            );

            return;
        }

        $this->redirectRoute(
            'persons.device-dispenses.view',
            [
                legalEntity(),
                'person' => $this->personId,
                'deviceDispense' => $deviceDispense->id,
            ],
            navigate: true,
        );
    }

    public function sync(): void
    {
        if ($this->cannotStartSync('device_dispense')) {
            return;
        }

        if ($this->shouldResumeSync('device_dispense') && $this->handleResumeLogic('device_dispense')) {
            return;
        }

        try {
            $response = EHealth::deviceDispense()->getBySearchParams(
                $this->uuid,
                $this->hasPatientAccess ? [] : ['performer_legal_entity' => legalEntity()->uuid],
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing device dispense');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::deviceDispense()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing device dispense');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages('device_dispense');
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_DEVICE_DISPENSE);
            Session::flash('success', __('device-dispenses.messages.synced_successfully'));
        }

        $this->loadFilterOptions();

        $this->isEHealthSearch = false;
        $this->resetPage();
    }

    /**
     * Open cancellation of one device dispense from the patient's record list.
     *
     * @param  string  $deviceDispenseUuid
     * @return void
     */
    public function openDeviceDispenseCancellation(string $deviceDispenseUuid): void
    {
        if (!Auth::user()->can('viewAny', DeviceDispense::class)) {
            Session::flash('error', __('device-dispenses.policy.view'));

            return;
        }

        validator(['uuid' => $deviceDispenseUuid], ['uuid' => ['required', 'uuid']])->validate();

        $deviceDispense = Repository::deviceDispense()
            ->findForPatientByUuid($this->patient(), $deviceDispenseUuid);

        abort_if($deviceDispense === null, 404);

        if (Auth::user()->cannot('view', [$deviceDispense, $this->patient()])) {
            Session::flash('error', __('device-dispenses.policy.view'));

            return;
        }

        if ($deviceDispense->status === Status::ENTERED_IN_ERROR) {
            return;
        }

        $this->openRecordCancellation('deviceDispenses', $deviceDispenseUuid);
    }

    /**
     * @inheritDoc
     */
    protected function encounterCancellationForm(): EncounterCancellationForm
    {
        return $this->form;
    }

    /**
     * @inheritDoc
     */
    protected function selectedCancellationStatusReasons(): array
    {
        return [
            'deviceDispenses' => FhirResource::make()
                ->coding('device_dispense_mark_in_error_reasons', $this->form->statusReason)
                ->toCodeableConcept(data_get($this->dictionaries, 'device_dispense_mark_in_error_reasons.' . $this->form->statusReason, '')),
        ];
    }

    /**
     * @inheritDoc
     */
    protected function afterEncounterCancelled(): void
    {
        $this->isEHealthSearch = false;
        $this->resetPage();
    }

    protected function paginateLocalDeviceDispenses(): LengthAwarePaginator
    {
        $paginator = DeviceDispense::readableFor($this->patient(), $this->hasPatientAccess)
            ->notInDraftEncounter($this->patient())
            ->withAllRelations()
            ->latest()
            ->paginate(config('pagination.per_page'));

        $performerUuids = $paginator->getCollection()
            ->map(static fn(DeviceDispense $dispense): ?string => $dispense->performer?->value)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $employeeNames = $this->getEmployeeNames($performerUuids);

        $legalEntityUuids = $paginator->getCollection()
            ->map(static fn(DeviceDispense $dispense): ?string => $dispense->performerLegalEntity?->value)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $legalEntityNames = $this->getLegalEntityNames($legalEntityUuids);

        $deviceNames = $this->getDeviceNames();

        $deviceRequestUuids = $paginator->getCollection()
            ->pluck('basedOn.value')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $deviceRequests = $this->personId === null
            ? collect()
            : DeviceRequestRequest::query()
                ->wherePersonId($this->personId)
                ->whereIn('uuid', $deviceRequestUuids)
                ->with('basedOn')
                ->get()
                ->keyBy('uuid');

        $activityUuids = $deviceRequests
            ->pluck('basedOn.value')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $carePlanActivities = CarePlanActivity::query()
            ->whereIn('uuid', $activityUuids)
            ->with('carePlan:id,uuid')
            ->get()
            ->keyBy('uuid');

        $encounterUuids = $paginator->getCollection()
            ->pluck('encounter.value')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $episodeIds = Repository::deviceDispense()->getEpisodeIdsByEncounterUuids(
            $this->patient(),
            $encounterUuids,
            $this->hasPatientAccess,
        );

        $paginator->setCollection(
            $paginator->getCollection()->map(
                function (DeviceDispense $dispense) use ($deviceRequests, $carePlanActivities, $employeeNames, $legalEntityNames, $deviceNames, $episodeIds): array {
                    $deviceRequest = $dispense->basedOn ? $deviceRequests->get($dispense->basedOn->value) : null;
                    $carePlanActivity = $deviceRequest?->basedOn ? $carePlanActivities->get($deviceRequest->basedOn->value) : null;
                    $data = Arr::toCamelCase($dispense->toArray());
                    $data['id'] = $dispense->id;
                    $data['deviceNames'] = $this->resolveDeviceNames($data['details'] ?? [], $deviceNames);
                    $performerUuid = $dispense->performer?->value;

                    if ($performerUuid && isset($employeeNames[$performerUuid])) {
                        data_set($data, 'performer.displayValue', $employeeNames[$performerUuid]);
                    }

                    $performerLegalEntityUuid = $dispense->performerLegalEntity?->value;

                    if ($performerLegalEntityUuid && isset($legalEntityNames[$performerLegalEntityUuid])) {
                        data_set($data, 'performerLegalEntity.displayValue', $legalEntityNames[$performerLegalEntityUuid]);
                    }

                    $data['procedureId'] = $dispense->partOf?->value;
                    $data['carePlanId'] = $carePlanActivity?->carePlan?->uuid;
                    $data['originEpisodeId'] = $dispense->originEpisodeId;
                    $data['encounterId'] = $dispense->encounter?->value;
                    $data['contextEpisodeId'] = $dispense->contextEpisodeId ?? $episodeIds[$data['encounterId']] ?? null;
                    $data['createdAt'] = $dispense->created_at?->toDateTimeString();

                    return $data;
                },
            ),
        );

        return $paginator;
    }

    /**
     * Fetch a single page of device dispenses from the eHealth API for the active search filters.
     *
     * @return LengthAwarePaginator
     */
    protected function searchDeviceDispensesFromEHealth(): LengthAwarePaginator
    {
        $perPage = config('pagination.per_page');
        $page = $this->getPage();

        try {
            $response = EHealth::deviceDispense()->getBySearchParams(
                $this->uuid,
                $this->buildSearchParams(),
            );

            $validatedData = $response->validate();

            Repository::deviceDispense()->assertPatientSubjects(
                $this->patient(),
                $validatedData,
            );

            $deviceDispenses = collect(Arr::toCamelCase($this->formatDatesForDisplay($validatedData, 'd.m.Y H:i')));
            $performerUuids = $deviceDispenses
                ->pluck('performer.identifier.value')
                ->filter()
                ->unique()
                ->values()
                ->all();

            $employeeNames = $this->getEmployeeNames($performerUuids);

            $legalEntityUuids = $deviceDispenses
                ->pluck('performerLegalEntity.identifier.value')
                ->filter()
                ->unique()
                ->values()
                ->all();

            $legalEntityNames = $this->getLegalEntityNames($legalEntityUuids);

            $deviceNames = $this->getDeviceNames();

            $encounterUuids = $deviceDispenses
                ->pluck('encounter.identifier.value')
                ->filter()
                ->unique()
                ->values()
                ->all();

            $episodeIds = Repository::deviceDispense()->getEpisodeIdsByEncounterUuids(
                $this->patient(),
                $encounterUuids,
                $this->hasPatientAccess,
            );

            $deviceDispenses = $deviceDispenses->map(
                function (array $deviceDispense) use ($employeeNames, $legalEntityNames, $deviceNames, $episodeIds): array {
                    $deviceDispense['deviceNames'] = $this->resolveDeviceNames($deviceDispense['details'] ?? [], $deviceNames);

                    $performerUuid = data_get($deviceDispense, 'performer.identifier.value');

                    if ($performerUuid && !data_get($deviceDispense, 'performer.displayValue') && isset($employeeNames[$performerUuid])) {
                        data_set($deviceDispense, 'performer.displayValue', $employeeNames[$performerUuid]);
                    }

                    $legalEntityUuid = data_get($deviceDispense, 'performerLegalEntity.identifier.value');

                    if ($legalEntityUuid && !data_get($deviceDispense, 'performerLegalEntity.displayValue') && isset($legalEntityNames[$legalEntityUuid])) {
                        data_set($deviceDispense, 'performerLegalEntity.displayValue', $legalEntityNames[$legalEntityUuid]);
                    }
                    $deviceDispense['procedureId'] = data_get($deviceDispense, 'partOf.identifier.value');
                    $deviceDispense['encounterId'] = data_get($deviceDispense, 'encounter.identifier.value');
                    $deviceDispense['contextEpisodeId'] = $deviceDispense['contextEpisodeId'] ?? $episodeIds[$deviceDispense['encounterId']] ?? null;
                    $deviceDispense['createdAt'] = data_get($deviceDispense, 'ehealthInsertedAt');

                    return $deviceDispense;
                },
            );

            $total = $response->getPaging()['total_entries'];
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while loading device dispenses');

            $deviceDispenses = collect();
            $total = 0;
        } catch (InvalidArgumentException $exception) {
            $this->handleDatabaseErrors($exception, 'Invalid patient context while loading device dispenses', __('device-dispenses.messages.invalid_patient_context'));

            $deviceDispenses = collect();
            $total = 0;
        }

        return new LengthAwarePaginator(
            $deviceDispenses,
            $total,
            $perPage,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
            ],
        );
    }

    private function getDeviceNames(): array
    {
        return collect($this->devices)
            ->pluck('name', 'uuid')
            ->filter()
            ->toArray();
    }

    /**
     * Resolve medical device names for all dispense details.
     *
     * @param  array  $details
     * @param  array  $deviceNames
     * @return array
     */
    private function resolveDeviceNames(array $details, array $deviceNames): array
    {
        return collect($details)
            ->map(function (array $detail) use ($deviceNames): string {
                $displayValue = data_get($detail, 'device.displayValue');

                if ($displayValue) {
                    return $displayValue;
                }

                $deviceUuid = data_get($detail, 'device.identifier.value') ?? data_get($detail, 'device.value');

                if ($deviceUuid) {
                    return $deviceNames[$deviceUuid] ?? $deviceUuid;
                }

                $deviceCode = data_get($detail, 'deviceCode.coding.0.code');
                $system = data_get($detail, 'deviceCode.coding.0.system');

                return $this->dictionaries[$system][$deviceCode] ?? $deviceCode ?? '-';
            })
            ->values()
            ->all();
    }

    private function loadFilterOptions(): void
    {
        $this->episodes = Repository::episode()->getByPersonId($this->patient());
        $this->relatedEpisodes = $this->episodes;
        $this->encounters = Repository::encounter()->getByPersonId($this->patient());

        $this->getDevices();
        $this->getDeviceTypes();
        $this->getOrganizationsFromDb();
        $this->getPractitionersFromDb();
        $this->getProceduresFromDb();
        $this->getDeviceRequestsFromDb();
        $this->getDivisionsFromDb();
        $this->getPrograms();
    }

    private function getDevices(): void
    {
        $this->devices = dictionary()->deviceDefinitions()
            ->map(static fn(array $deviceDefinition): array => [
                'uuid' => $deviceDefinition['id'],
                'name' => data_get($deviceDefinition, 'device_names.0.name') ?? $deviceDefinition['id'],
            ])
            ->unique('uuid')
            ->sortBy('name')
            ->values()
            ->toArray();
    }

    private function getDeviceTypes(): void
    {
        $this->deviceTypes = collect(($this->dictionaries['eHealth/assistive_devices'] ?? []) + ($this->dictionaries['device_definition_classification_type'] ?? []))
            ->map(static fn(string $name, string|int $code): array => [
                'code' => (string) $code,
                'name' => $name,
            ])
            ->sortBy('name')
            ->values()
            ->toArray();
    }

    private function getOrganizationsFromDb(): void
    {
        $this->organizations = LegalEntity::query()
            ->when(!$this->hasPatientAccess, static fn($query) => $query->whereUuid(legalEntity()->uuid))
            ->get(['uuid', 'edr', 'beneficiary'])
            ->map->only(['uuid', 'name'])
            ->toArray();
    }

    private function getPractitionersFromDb(): void
    {
        $this->practitioners = Employee::whereLegalEntityId(legalEntity()->id)
            ->active()
            ->select(['uuid', 'party_id'])
            ->with('party:id,last_name,first_name,second_name')
            ->get()
            ->map(static fn(Employee $employee): array => [
                'uuid' => $employee->uuid,
                'name' => $employee->fullName,
            ])
            ->toArray();
    }

    private function getProceduresFromDb(): void
    {
        $services = collect(dictionary()->services()->flattened()->toArray())
            ->mapWithKeys(static function (array $service): array {
                $name = collect([
                    data_get($service, 'code'),
                    data_get($service, 'name'),
                ])->filter()->implode(' | ');

                return [
                    data_get($service, 'id') => $name,
                ];
            });

        $this->procedures = Procedure::forPatient($this->patient())
            ->with('code')
            ->get(['id', 'uuid', 'code_id'])
            ->map(static function (Procedure $procedure) use ($services): array {
                return [
                    'uuid' => $procedure->uuid,
                    'name' => $services->get($procedure->code?->value) ?: $procedure->uuid,
                ];
            })
            ->sortBy('name')
            ->values()
            ->toArray();
    }

    /**
     * Get device requests referenced by readable device dispenses.
     *
     * @return void
     */
    private function getDeviceRequestsFromDb(): void
    {
        $this->deviceRequests = DeviceDispense::readableFor($this->patient(), $this->hasPatientAccess)
            ->notInDraftEncounter($this->patient())
            ->whereNotNull('based_on_id')
            ->with('basedOn')
            ->get(['id', 'based_on_id'])
            ->map(static fn(DeviceDispense $dispense): array => [
                'uuid' => $dispense->basedOn?->value,
                'name' => $dispense->basedOn?->displayValue ?: $dispense->basedOn?->value,
            ])
            ->filter(static fn(array $request): bool => !empty($request['uuid']))
            ->unique('uuid')
            ->sortBy('name')
            ->values()
            ->toArray();
    }

    /**
     * Get divisions of the current legal entity.
     *
     * @return void
     */
    private function getDivisionsFromDb(): void
    {
        $this->divisions = legalEntity()->divisions()
            ->whereNotNull('uuid')
            ->orderBy('name')
            ->get(['uuid', 'name'])
            ->toArray();
    }

    /**
     * Get medical programs for medical devices.
     *
     * @return void
     */
    private function getPrograms(): void
    {
        $this->programs = dictionary()->medicalPrograms()
            ->where('type', Type::DEVICE->value)
            ->map(static fn(array $program): array => [
                'uuid' => $program['id'],
                'name' => $program['name'],
            ])
            ->sortBy('name')
            ->values()
            ->toArray();
    }

    private function getEmployeeNames(array $uuids): array
    {
        return Employee::query()
            ->whereIn('uuid', $uuids)
            ->with('party:id,last_name,first_name,second_name')
            ->get(['uuid', 'party_id'])
            ->mapWithKeys(static fn(Employee $employee): array => [
                $employee->uuid => $employee->fullName,
            ])
            ->filter()
            ->toArray();
    }

    private function getLegalEntityNames(array $uuids): array
    {
        return LegalEntity::query()
            ->whereIn('uuid', $uuids)
            ->get(['uuid', 'edr', 'beneficiary'])
            ->mapWithKeys(static fn(LegalEntity $legalEntity): array => [
                $legalEntity->uuid => $legalEntity->name,
            ])
            ->filter()
            ->toArray();
    }

    private function buildSearchParams(): array
    {
        $performerLegalEntityId = $this->hasPatientAccess ? null : legalEntity()->uuid;

        return array_filter([
            ...$this->appliedFilters,
            'performer_legal_entity' => $performerLegalEntityId ?? ($this->appliedFilters['performer_legal_entity'] ?? null),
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
            'device' => $this->filterDeviceId ?: null,
            'device_code' => $this->filterDeviceCode ?: null,
            'encounter' => $this->filterEncounterId ?: null,
            'status' => $this->filterStatus ?: null,
            'context_episode_id' => $this->filterEpisodeId ?: null,
            'performer_legal_entity' => $this->filterOrganization ?: null,
            'performer' => $this->filterPractitioner ?: null,
            'part_of' => $this->filterProcedureId ?: null,
            'based_on' => $this->filterBasedOnId ?: null,
            'location' => $this->filterLocationId ?: null,
            'program' => $this->filterProgramId ?: null,
            'origin_episode_id' => $this->filterRelatedEpisodeId ?: null,
            'when_handed_over_from' => $this->filterDispenseDateFrom
                ? CarbonImmutable::createFromFormat(config('app.date_format'), $this->filterDispenseDateFrom, config('app.timezone'))
                    ->startOfDay()
                    ->utc()
                    ->toIso8601ZuluString() : null,
            'when_handed_over_to' => $this->filterDispenseDateTo
                ? CarbonImmutable::createFromFormat(config('app.date_format'), $this->filterDispenseDateTo, config('app.timezone'))
                    ->endOfDay()
                    ->utc()
                    ->toIso8601ZuluString() : null,
            'inserted_at_from' => $this->filterCreatedAtFrom
                ? CarbonImmutable::createFromFormat(config('app.date_format'), $this->filterCreatedAtFrom, config('app.timezone'))
                    ->startOfDay()
                    ->utc()
                    ->toIso8601ZuluString() : null,
            'inserted_at_to' => $this->filterCreatedAtTo
                ? CarbonImmutable::createFromFormat(config('app.date_format'), $this->filterCreatedAtTo, config('app.timezone'))
                    ->endOfDay()
                    ->utc()
                    ->toIso8601ZuluString() : null,
        ]);

        $this->isEHealthSearch = true;
    }

    protected function filterValidationRules(): array
    {
        return [
            'filterDeviceId' => ['nullable', 'uuid'],
            'filterDeviceCode' => [
                'nullable',
                'string',
                new InDictionary([
                    'eHealth/assistive_devices',
                    'device_definition_classification_type',
                ]),
            ],
            'filterEncounterId' => ['nullable', 'uuid'],
            'filterStatus' => ['nullable', Rule::in(Status::values())],
            'filterEpisodeId' => ['nullable', 'uuid'],
            'filterOrganization' => ['nullable', 'uuid'],
            'filterPractitioner' => ['nullable', 'uuid'],
            'filterProcedureId' => ['nullable', 'uuid'],
            'filterBasedOnId' => ['nullable', 'uuid'],
            'filterLocationId' => ['nullable', 'uuid'],
            'filterProgramId' => ['nullable', 'uuid'],
            'filterRelatedEpisodeId' => ['nullable', 'uuid'],
            'filterDispenseDateFrom' => ['nullable', 'date_format:' . config('app.date_format')],
            'filterDispenseDateTo' => ['nullable', 'date_format:' . config('app.date_format')],
            'filterCreatedAtFrom' => ['nullable', 'date_format:' . config('app.date_format')],
            'filterCreatedAtTo' => ['nullable', 'date_format:' . config('app.date_format')],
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
            'filterDeviceId' => __('devices.device_id'),
            'filterDeviceCode' => __('device-dispenses.type'),
            'filterEncounterId' => __('patients.encounter_id'),
            'filterStatus' => __('forms.status.label'),
            'filterEpisodeId' => __('episodes.id'),
            'filterOrganization' => __('devices.legal_entity'),
            'filterPractitioner' => __('forms.employee'),
            'filterProcedureId' => __('device-dispenses.procedure_id'),
            'filterBasedOnId' => __('device-dispenses.prescription_erequest'),
            'filterLocationId' => __('device-dispenses.division'),
            'filterProgramId' => __('device-dispenses.program'),
            'filterRelatedEpisodeId' => __('device-dispenses.related_prescription_episode_id'),
            'filterDispenseDateFrom' => __('device-dispenses.filter_date_range'),
            'filterDispenseDateTo' => __('device-dispenses.filter_date_range'),
            'filterCreatedAtFrom' => __('forms.filter_created_at_range'),
            'filterCreatedAtTo' => __('forms.filter_created_at_range'),
        ];
    }

    public function render(): View
    {
        return view('livewire.device-dispense.device-dispenses');
    }
}
