<?php

declare(strict_types=1);

namespace App\Livewire\Equipment;

use App\Classes\eHealth\Api\Responses\Collections\EquipmentDetails;
use App\Classes\eHealth\Api\Responses\Collections\EquipmentGetMany;
use App\Classes\eHealth\EHealth;
use App\Dto\Equipment\Model as EquipmentData;
use App\Enums\Equipment\AvailabilityStatus;
use App\Enums\Equipment\Status;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\EquipmentSync;
use App\Livewire\Equipment\Traits\StatusTrait;
use App\Models\Employee\Employee;
use App\Models\Equipment;
use App\Models\LegalEntity;
use App\Models\User;
use App\Notifications\SyncNotification;
use App\Repositories\Repository;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\FormTrait;
use Illuminate\Bus\Batch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

class EquipmentIndex extends Component
{
    use BatchLegalEntityQueries;
    use FormTrait;
    use StatusTrait;
    use WithPagination;

    protected const string BATCH_NAME = 'EquipmentSync';

    /**
     * Whether the list shows equipment found in eHealth.
     *
     * @var bool
     */
    #[Locked]
    #[Url(as: 'search', except: false)]
    public bool $isEHealthSearch = false;

    /**
     * Search by equipment name.
     *
     * @var string
     */
    #[Url(as: 'name', except: '')]
    public string $searchByName = '';

    /**
     * Search by inventory number.
     *
     * @var string
     */
    #[Url(as: 'inventory_number', except: '')]
    public string $inventoryNumberFilter = '';

    /**
     * Search by equipment type.
     *
     * @var string
     */
    #[Url(as: 'type', except: '')]
    public string $typeFilter = '';

    /**
     * List of divisions in the current legal entity.
     *
     * @var array
     */
    public array $divisions;

    /**
     * Search by eHealth division UUID.
     *
     * @var string
     */
    #[Url(as: 'division', except: '')]
    public string $divisionFilter = '';

    /**
     * Search by equipment status.
     *
     * @var string
     */
    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    /**
     * Search by equipment availability status.
     *
     * @var string
     */
    #[Url(as: 'availability_status', except: '')]
    public string $availabilityStatusFilter = '';

    /**
     * Search by device definition UUID.
     *
     * @var string
     */
    #[Url(as: 'device_definition', except: '')]
    public string $deviceDefinitionFilter = '';

    /**
     * Search by equipment model number.
     *
     * @var string
     */
    #[Url(as: 'model_number', except: '')]
    public string $modelNumberFilter = '';

    /**
     * Search by manufacturer.
     *
     * @var string
     */
    #[Url(as: 'manufacturer', except: '')]
    public string $manufacturerFilter = '';

    /**
     * Search by recorder UUID.
     *
     * @var string
     */
    #[Url(as: 'recorder', except: '')]
    public string $recorderFilter = '';

    /**
     * Search by equipment serial number.
     *
     * @var string
     */
    #[Url(as: 'serial_number', except: '')]
    public string $serialNumberFilter = '';

    /**
     * Search by creation date from.
     *
     * @var string
     */
    #[Url(as: 'created_from', except: '')]
    public string $createdFromFilter = '';

    /**
     * Search by creation date to.
     *
     * @var string
     */
    #[Url(as: 'created_to', except: '')]
    public string $createdToFilter = '';

    /**
     * Validated filters of the active eHealth search, used for every page of its results.
     *
     * @var array
     */
    #[Locked]
    public array $appliedFilters = [];

    /**
     * Represents the current synchronization status for the component.
     *
     * @var string
     */
    public string $syncStatus = '';

    public array $dictionaryNames = ['device_definition_classification_type', 'equipment_status_reasons'];

    #[Computed]
    public function isSync(): bool
    {
        return $this->isSyncProcessing();
    }

    /**
     * Get the synchronization status of the equipment entity
     *
     * @return string The current sync status
     */
    protected function getSyncStatus(): string
    {
        return legalEntity()->getEntityStatus(LegalEntity::ENTITY_EQUIPMENT) ?? '';
    }

    /**
     * Determine if a synchronization process is currently running.
     *
     * @return bool True if a sync process is actively processing, false otherwise.
     */
    protected function isSyncProcessing(): bool
    {
        // Set the sync status only for Equipment
        $this->syncStatus = $this->getSyncStatus();

        // Require the overall synchronization to be completed
        $legalEntitySync = legalEntity()->isSyncBlocked(LegalEntity::ENTITY_EQUIPMENT);

        // Get the sync status only for Division
        $divisionSyncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_DIVISION);

        // Get the sync status only for HealthCare Service
        $healthCareServiceSyncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_HEALTHCARE_SERVICE);

        // Get the sync status only for HealthCare Service
        $employeeSyncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE);

        // Determine if either the Equipment's sync is in progress
        $equipmentSync = $this->isEntitySyncIsInProgress($this->syncStatus);

        // Determine if either the Division's sync is in progress
        $divisionSync = $divisionSyncStatus !== JobStatus::COMPLETED->value;

        // Determine if either the HealthCare Service's sync is in progress
        $healthCareServiceSync = $healthCareServiceSyncStatus !== JobStatus::COMPLETED->value;

        // Determine if either the Employee's sync is in progress
        $employeeSync = $employeeSyncStatus !== JobStatus::COMPLETED->value;

        // Return true if either sync is in progress
        return $equipmentSync
            || $legalEntitySync
            || $divisionSync
            || $healthCareServiceSync
            || $employeeSync;
    }

    public function boot(): void
    {
        // This will ensure that the 'isSync' computed property is not cached between requests
        unset($this->isSync);
    }

    public function mount(LegalEntity $legalEntity): void
    {
        $this->getDictionary();

        $this->divisions = $legalEntity->divisions()->select(['uuid', 'name'])->whereNotNull('uuid')->get()->toArray();
        $this->syncStatus = $this->getSyncStatus();

        if ($this->isEHealthSearch) {
            $this->isEHealthSearch = false;
            $this->applySearchFilters();
        }
    }

    /**
     * Get employees available as equipment recorders, with the position that tells apart the employees of one person.
     *
     * @return array
     */
    #[Computed]
    public function recorders(): array
    {
        $positions = dictionary()->basics()->byName('POSITION', onlyActive: false)->asCodeDescription();

        return legalEntity()->employees()
            ->whereNotNull('uuid')
            ->with('party:id,first_name,last_name,second_name')
            ->get(['id', 'uuid', 'party_id', 'position'])
            ->sortBy('fullName')
            ->map(static fn(Employee $employee): array => [
                'uuid' => $employee->uuid,
                'name' => $employee->fullName . ' - ' . ($positions[$employee->position] ?? $employee->position),
            ])
            ->values()
            ->all();
    }

    /**
     * Activate equipment search in eHealth.
     *
     * @return void
     */
    public function search(): void
    {
        if (Auth::user()->cannot('viewAny', Equipment::class)) {
            Session::flash('error', __('equipments.policy.view_any'));

            return;
        }

        $this->applySearchFilters();
        $this->resetPage();
    }

    /**
     * Clear filters and switch back to the local equipment list.
     *
     * @return void
     */
    public function resetFilters(): void
    {
        $this->reset([
            'searchByName',
            'inventoryNumberFilter',
            'typeFilter',
            'divisionFilter',
            'deviceDefinitionFilter',
            'modelNumberFilter',
            'manufacturerFilter',
            'recorderFilter',
            'serialNumberFilter',
            'createdFromFilter',
            'createdToFilter',
            'statusFilter',
            'availabilityStatusFilter',
            'isEHealthSearch',
            'appliedFilters',
        ]);

        $this->resetValidation();
        $this->resetPage();
    }

    public function sync(): void
    {
        if (Auth::user()->cannot('sync', Equipment::class)) {
            Session::flash('error', __('equipments.policy.sync'));

            return;
        }

        if ($this->isSyncProcessing()) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        $user = Auth::user();
        $token = Session::get(config('ehealth.api.oauth.bearer_token'));

        // Try to resume previous sync if it was paused or failed
        if ($this->syncStatus === JobStatus::PAUSED->value || $this->syncStatus === JobStatus::FAILED->value) {
            if ($this->resumeSynchronization($user, $token)) {
                Session::flash('success', __('forms.success.sync_resumed'));

                $user->notify(new SyncNotification('equipment', 'resumed'));

                return;
            }

            // The failed batch could have been restarted by a concurrent request, so don't start a full sync over it
            if ($this->hasRunningBatch([self::BATCH_NAME])) {
                Session::flash('error', __('forms.errors.sync_already_running'));

                return;
            }
        }

        try {
            $response = EHealth::equipment()->getMany();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error connecting when getting a equipment list');

            return;
        }

        try {
            Repository::equipment()->sync(
                legalEntity(),
                $response->validate(),
                resolveParents: !$response->isNotLast(),
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Error while synchronizing equipments with eHealth: ',
                __('equipments.errors.sync_failed'),
            );

            return;
        }

        // If there are more pages, dispatch a job to handle the rest
        if ($response->isNotLast()) {
            try {
                $user->notify(new SyncNotification('equipment', 'started'));
                $this->dispatchNextSyncJobs($user, $token);
                Session::flash('success', __('forms.success.sync_started'));
            } catch (Throwable $exception) {
                Log::error('Failed to dispatch EquipmentSync batch', ['exception' => $exception]);

                $user->notify(new SyncNotification('equipment', 'failed'));
            }
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_EQUIPMENT);

            Session::flash('success', __('forms.success.updated'));
        }
    }

    /**
     * Validate equipment search filters.
     *
     * @return void
     */
    protected function validateSearchFilters(): void
    {
        $this->validate([
            'searchByName' => ['nullable', 'string', 'max:255'],
            'inventoryNumberFilter' => ['nullable', 'string', 'max:255'],
            'typeFilter' => ['nullable', 'string', 'max:255'],
            'divisionFilter' => [
                'nullable',
                'uuid',
                Rule::exists('divisions', 'uuid')
                    ->where('legal_entity_id', legalEntity()->id),
            ],
            'statusFilter' => [
                'nullable',
                'string',
                Rule::in(array_keys(Status::searchableOptions())),
            ],
            'availabilityStatusFilter' => [
                'nullable',
                'string',
                Rule::in(AvailabilityStatus::values()),
            ],
            'deviceDefinitionFilter' => ['nullable', 'uuid'],
            'modelNumberFilter' => ['nullable', 'string', 'max:255'],
            'manufacturerFilter' => ['nullable', 'string', 'max:255'],
            'recorderFilter' => ['nullable', 'uuid'],
            'serialNumberFilter' => ['nullable', 'string', 'max:255'],
            'createdFromFilter' => ['nullable', 'date_format:Y-m-d'],
            'createdToFilter' => [
                'nullable',
                'date_format:Y-m-d',
                ...(
                    filled($this->createdFromFilter)
                        ? ['after_or_equal:createdFromFilter']
                        : []
                ),
            ],
        ]);
    }

    /**
     * Name the filter fields the way they are labeled for the user.
     *
     * @return array
     */
    protected function validationAttributes(): array
    {
        return [
            'searchByName' => __('forms.name'),
            'inventoryNumberFilter' => __('equipments.inventory_number'),
            'typeFilter' => __('equipments.type_medical_device'),
            'divisionFilter' => __('forms.division_name'),
            'statusFilter' => __('forms.status.label'),
            'availabilityStatusFilter' => __('equipments.availability_status.label'),
            'deviceDefinitionFilter' => __('equipments.device_definition'),
            'modelNumberFilter' => __('equipments.model_number'),
            'manufacturerFilter' => __('equipments.manufacturer'),
            'recorderFilter' => __('equipments.recorded_by'),
            'serialNumberFilter' => __('equipments.serial_number'),
            'createdFromFilter' => __('forms.created_at'),
            'createdToFilter' => __('forms.created_at'),
        ];
    }

    /**
     * Validate the search filters and keep them for every page of the eHealth search.
     *
     * @return void
     */
    protected function applySearchFilters(): void
    {
        $this->validateSearchFilters();

        $this->appliedFilters = array_filter([
            'name' => trim($this->searchByName),
            'inventory_number' => $this->inventoryNumberFilter,
            'division_id' => $this->divisionFilter,
            'device_definition_id' => $this->deviceDefinitionFilter,
            'type' => $this->typeFilter,
            'model_number' => $this->modelNumberFilter,
            'manufacturer' => $this->manufacturerFilter,
            'recorder' => $this->recorderFilter,
            'serial_number' => $this->serialNumberFilter,
            'created_from' => $this->createdFromFilter,
            'created_to' => $this->createdToFilter,
            'status' => $this->statusFilter,
            'availability_status' => $this->availabilityStatusFilter,
        ], static fn(mixed $value): bool => filled($value));

        $this->isEHealthSearch = true;
    }

    /**
     * Resume the synchronization process for a user with the provided token.
     *
     * This method handles the continuation of a previously initiated synchronization
     * operation for a specific user using an authentication or session token.
     *
     * @param  User  $user  The user instance for whom synchronization should be resumed
     * @param  string  $token  The authentication or session token used to resume the sync process
     * @return bool True if a failed batch was found and restarted
     */
    protected function resumeSynchronization(User $user, string $token): bool
    {
        $encryptedToken = Crypt::encryptString($token);

        // Find all the Equipment's failed batches for this legal entity and retry them
        $failedBatches = $this->findFailedBatchesByLegalEntity(legalEntity()->id, 'ASC');

        foreach ($failedBatches as $batch) {
            if ($this->baseBatchName($batch->name) === self::BATCH_NAME) {
                Log::info('Resuming Equipment sync batch: ' . $batch->name . ' id: ' . $batch->id);

                if ($this->restartBatch(
                    $batch,
                    $user,
                    $encryptedToken,
                    legalEntity(),
                    fn() => legalEntity()?->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_EQUIPMENT),
                )) {
                    return true;
                }
            }
        }

        return false;
    }

    #[Computed]
    public function equipments(): LengthAwarePaginator
    {
        return $this->isEHealthSearch
            ? $this->searchEquipmentsFromEHealth()
            : legalEntity()->equipments()
                ->with(['names', 'division'])
                ->orderByDesc('ehealth_inserted_at')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(config('pagination.per_page'));
    }

    /**
     * Search equipment in eHealth using server-side pagination.
     *
     * @return LengthAwarePaginator
     */
    protected function searchEquipmentsFromEHealth(): LengthAwarePaginator
    {
        $perPage = config('pagination.per_page');
        $page = $this->getPage();
        $equipments = [];
        $total = 0;

        try {
            $response = EHealth::equipment()->getMany([
                ...$this->appliedFilters,
                'page' => $page,
                'page_size' => $perPage,
            ]);

            $equipments = array_map(
                static fn(EquipmentDetails $details): EquipmentData
                    => objectMapper()->map($details, EquipmentData::class),
                $response->validate()->all(),
            );

            $total = (int) ($response->getPaging()['total_entries'] ?? 0);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while searching equipment in eHealth');
        } catch (ValidationException $exception) {
            Log::error('Failed to validate eHealth equipment search results', [
                'exception' => $exception,
            ]);

            Session::flash('error', __('equipments.errors.search_failed'));
        }

        return new LengthAwarePaginator(collect($equipments), $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    /**
     * Get local equipment matching the current eHealth search page.
     *
     * @return Collection
     */
    #[Computed]
    public function localEquipments(): Collection
    {
        return legalEntity()->equipments()
            ->whereIn('uuid', $this->equipments->pluck('uuid'))
            ->get()
            ->keyBy('uuid');
    }

    /**
     * Get divisions matching the current eHealth search page.
     *
     * @return Collection
     */
    #[Computed]
    public function divisionsByUuid(): Collection
    {
        return legalEntity()->divisions()
            ->whereIn(
                'uuid',
                $this->equipments->pluck('divisionUuid')->filter()->unique(),
            )
            ->get()
            ->keyBy('uuid');
    }

    /**
     * Synchronize equipment found in eHealth before opening it.
     *
     * @param  string  $uuid
     * @return void
     */
    public function syncByUuid(string $uuid): void
    {
        if (Auth::user()->cannot('sync', Equipment::class)) {
            Session::flash('error', __('equipments.policy.sync'));

            return;
        }

        try {
            $response = EHealth::equipment()->getById($uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle("Error while getting equipment $uuid");

            return;
        }

        try {
            Repository::equipment()->sync(
                legalEntity(),
                new EquipmentGetMany([$response->validate()]),
                resolveParents: true,
            );

            $equipment = legalEntity()->equipments()->whereUuid($uuid)->firstOrFail();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                "Failed to store equipment $uuid found in eHealth",
                __('equipments.errors.sync_failed'),
            );

            return;
        }

        $this->redirectRoute('equipment.view', [legalEntity(), $equipment->getKey()], navigate: true);
    }

    /**
     * Delete the draft of equipment.
     *
     * @param  Equipment  $equipment
     * @return void
     */
    public function delete(Equipment $equipment): void
    {
        if (Auth::user()->cannot('delete', $equipment)) {
            Session::flash('error', __('equipments.policy.delete'));

            return;
        }

        try {
            if (!Repository::equipment()->deleteDraft($equipment)) {
                Session::flash('error', __('equipments.policy.delete'));

                return;
            }

            Session::flash('success', __('equipments.success.draft_deleted'));
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to delete equipment draft');
        }
    }

    /**
     * Dispatch next sync jobs for remaining pages.
     *
     * @param  User  $user
     * @param  string  $token
     * @return void
     * @throws Throwable
     */
    protected function dispatchNextSyncJobs(User $user, string $token): void
    {
        Bus::batch([new EquipmentSync(legalEntity(), page: 2)])
            ->withOption('legal_entity_id', legalEntity()->id)
            ->withOption('token', Crypt::encryptString($token))
            ->withOption('user', $user)
            ->withOption('sync_entity', LegalEntity::ENTITY_EQUIPMENT)
            ->catch(function (Batch $batch, Throwable $exception) use ($user) {
                Log::error('Equipment sync batch failed.', [
                    'batch_id' => $batch->id,
                    'exception' => $exception,
                ]);

                $user->notify(new SyncNotification('equipment', 'failed'));
            })
            ->onQueue('sync')
            ->name(self::BATCH_NAME)
            ->dispatch();

        legalEntity()->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_EQUIPMENT);
    }

    public function render(): View
    {
        return view('livewire.equipment.equipment-index', ['equipments' => $this->equipments]);
    }
}
