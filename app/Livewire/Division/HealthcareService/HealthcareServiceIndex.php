<?php

declare(strict_types=1);

namespace App\Livewire\Division\HealthcareService;

use App\Classes\eHealth\Api\Responses\Collections\HealthcareServiceDetails;
use App\Classes\eHealth\Api\Responses\Collections\HealthcareServiceGetMany;
use App\Classes\eHealth\EHealth;
use App\Dto\HealthcareService\Model as HealthcareServiceData;
use App\Enums\HealthcareService\Status;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\HealthcareServiceSync;
use App\Livewire\Division\HealthcareService\Traits\ChangesStatus;
use App\Models\Division;
use App\Models\HealthcareService;
use App\Models\LegalEntity;
use App\Models\User;
use App\Notifications\SyncNotification;
use App\Repositories\Repository;
use App\Rules\InDictionary;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\LogsExceptions;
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

class HealthcareServiceIndex extends Component
{
    use BatchLegalEntityQueries;
    use ChangesStatus;
    use LogsExceptions;
    use WithPagination;

    protected const string BATCH_NAME = 'HealthcareServiceSync';

    #[Locked]
    public ?string $divisionUuid = null;

    /**
     * Represents the current synchronization status for the component.
     *
     * @var string
     */
    public string $syncStatus = '';

    /**
     * Whether the list shows the services found in eHealth by the filters instead of the stored ones.
     *
     * @var bool
     */
    #[Locked]
    #[Url(as: 'search', except: false)]
    public bool $isEHealthSearch = false;

    #[Url(as: 'speciality_type', except: '')]
    public string $filterSpecialityType = '';

    #[Url(as: 'category', except: '')]
    public string $filterCategory = '';

    #[Url(as: 'type', except: '')]
    public string $filterType = '';

    #[Url(as: 'providing_condition', except: '')]
    public string $filterProvidingCondition = '';

    #[Url(as: 'division')]
    public ?int $filterDivision = null;

    #[Url(as: 'status', except: '')]
    public string $filterStatus = '';

    /**
     * Validated filters of the active eHealth search, used for every page of its results.
     *
     * @var array
     */
    #[Locked]
    public array $appliedFilters = [];

    /**
     * Dictionaries of the filters and the table columns.
     *
     * @var array
     */
    protected array $dictionaryNames = [
        'SPECIALITY_TYPE',
        'PROVIDING_CONDITION',
        'HEALTHCARE_SERVICE_CATEGORIES',
        'HEALTHCARE_SERVICE_PHARMACY_DRUGS_TYPES',
    ];

    public function mount(LegalEntity $legalEntity, Division $division): void
    {
        $this->divisionUuid = $division->uuid;

        // Get the sync status only for Healthcare Service
        $this->syncStatus = $this->getSyncStatus();

        if ($this->isEHealthSearch) {
            $this->isEHealthSearch = false;
            $this->applySearchFilters();
        }
    }

    /**
     * Data of the healthcare services found in eHealth by the filters after a search, otherwise the stored services that
     * match them.
     *
     * @return LengthAwarePaginator
     */
    #[Computed]
    public function healthcareServices(): LengthAwarePaginator
    {
        $this->divisionUuid = $this->filterDivision
            ? legalEntity()->divisions()->findOrFail($this->filterDivision)->uuid
            : null;

        return $this->isEHealthSearch ? $this->searchHealthcareServicesFromEHealth() : $this->paginateLocalHealthcareServices();
    }

    /**
     * Active dictionary values to choose from in the filters.
     *
     * @return array
     */
    #[Computed]
    public function dictionaries(): array
    {
        return dictionary()->basics()->getMultipleFormatted($this->dictionaryNames)->toArray();
    }

    /**
     * Dictionary labels for the table, including inactive values of services saved earlier.
     *
     * @return array
     */
    #[Computed]
    public function dictionaryLabels(): array
    {
        return dictionary()->basics()->getMultipleFormatted($this->dictionaryNames, onlyActive: false)->toArray();
    }

    /**
     * Divisions of the current legal entity to filter by. The search sends the division's uuid, so a draft without one
     * isn't offered.
     *
     * @return array
     */
    #[Computed]
    public function divisions(): array
    {
        return legalEntity()->divisions()->whereNotNull('uuid')->get(['id', 'name'])->toArray();
    }

    /**
     * Active divisions of the current legal entity to create a service in, by id.
     *
     * @return array
     */
    #[Computed]
    public function divisionOptions(): array
    {
        return legalEntity()->divisions()->active()->whereNotNull('uuid')->pluck('name', 'id')->all();
    }

    /**
     * Stored records of the services found in eHealth, by uuid: the row actions work on them.
     *
     * @return Collection
     */
    #[Computed]
    public function localHealthcareServices(): Collection
    {
        return legalEntity()->healthcareServices()
            ->with('division')
            ->whereIn('uuid', $this->healthcareServices->pluck('uuid'))
            ->get()
            ->keyBy('uuid');
    }

    /**
     * Divisions of the services found in eHealth, by uuid.
     *
     * @return Collection
     */
    #[Computed]
    public function divisionsByUuid(): Collection
    {
        return legalEntity()->divisions()
            ->whereIn('uuid', $this->healthcareServices->pluck('divisionUuid')->unique())
            ->get()
            ->keyBy('uuid');
    }

    /**
     * Whether a synchronization of healthcare services or of divisions is running.
     *
     * @return bool
     */
    #[Computed]
    public function isSync(): bool
    {
        return $this->isSyncProcessing();
    }

    /**
     * Whether the last synchronization stopped and can be resumed.
     *
     * @return bool
     */
    #[Computed]
    public function isSyncResumable(): bool
    {
        return in_array($this->syncStatus, [JobStatus::PAUSED->value, JobStatus::FAILED->value], true);
    }

    /**
     * Search eHealth by the chosen filters from the first page.
     *
     * @return void
     */
    public function search(): void
    {
        $this->applySearchFilters();
        $this->resetPage();
    }

    /**
     * Clear all filters and return to the first page of the stored services.
     *
     * @return void
     */
    public function resetFilters(): void
    {
        $this->reset(
            'filterSpecialityType',
            'filterCategory',
            'filterType',
            'filterProvidingCondition',
            'filterDivision',
            'filterStatus',
            'isEHealthSearch',
            'appliedFilters',
        );
        $this->resetValidation();
        $this->resetPage();
    }

    /**
     * Open the create page with the divisions chosen in the header, so the service is created in each of them.
     *
     * @param  array  $divisionIds
     * @return void
     */
    public function openCreatePage(array $divisionIds): void
    {
        if (Auth::user()->cannot('create', HealthcareService::class)) {
            Session::flash('error', __('healthcare-services.policy.create'));

            return;
        }

        $availableDivisionIds = legalEntity()->divisions()
            ->active()
            ->whereNotNull('uuid')
            ->whereIn('id', array_map(intval(...), $divisionIds))
            ->pluck('id');
        if ($availableDivisionIds->isEmpty()) {
            return;
        }

        // The ids are appended as they are, since route() would encode the commas between them
        $this->redirect(
            route('healthcare-services.create', [legalEntity(), $availableDivisionIds->first()])
                . '?divisions=' . $availableDivisionIds->implode(','),
            navigate: true,
        );
    }

    /**
     * Store a service found in eHealth that isn't stored yet, as the synchronization does.
     *
     * @param  string  $uuid
     * @param  string|null  $page  Page to open once the service is stored: show or update
     * @return int|null Id of the stored service, null when it couldn't be stored
     */
    public function syncByUuid(string $uuid, ?string $page = null): ?int
    {
        if (Auth::user()->cannot('syncByUuid', HealthcareService::class)) {
            Session::flash('error', __('healthcare-services.policy.sync'));

            return null;
        }

        try {
            $response = EHealth::healthcareService()->getById($uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle("Error when getting $uuid healthcare service");

            return null;
        }

        try {
            Repository::healthcareService()->sync(legalEntity(), new HealthcareServiceGetMany([$response->validate()]));
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                "Failed to store $uuid healthcare service found in eHealth",
                __('healthcare-services.error.sync_failed'),
            );

            return null;
        }

        $healthcareService = legalEntity()->healthcareServices()->whereUuid($uuid)->firstOrFail();

        if (in_array($page, ['show', 'update'], true)) {
            $this->redirectRoute(
                "healthcare-services.$page",
                [legalEntity(), $healthcareService->divisionId, $healthcareService->id],
                navigate: true,
            );
        }

        return $healthcareService->id;
    }

    /**
     * Delete the draft of a healthcare service.
     *
     * @param  HealthcareService  $healthcareService
     * @return void
     */
    public function delete(HealthcareService $healthcareService): void
    {
        if (Auth::user()->cannot('delete', $healthcareService)) {
            Session::flash('error', __('healthcare-services.policy.delete'));

            return;
        }

        try {
            Repository::healthcareService()->deleteDraft($healthcareService);

            Session::flash('success', __('healthcare-services.success.draft_deleted'));
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while deleting healthcare service: ');

            return;
        }
    }

    /**
     * Synchronize healthcare services with eHealth or resume the stopped synchronization.
     *
     * @return void
     */
    public function sync(): void
    {
        if ($this->isSyncProcessing()) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        if (Auth::user()->cannot('sync', HealthcareService::class)) {
            Session::flash('error', __('healthcare-services.policy.sync'));

            return;
        }

        $token = Session::get(config('ehealth.api.oauth.bearer_token'));
        $user = Auth::user();

        // Try to resume previous sync if it was paused or failed
        if ($this->isSyncResumable) {
            if ($this->resumeSynchronization($user, $token)) {
                Session::flash('success', __('forms.success.sync_resumed'));

                $user->notify(new SyncNotification('hcs', 'resumed'));

                return;
            }

            // The failed batch could have been restarted by a concurrent request, so don't start a full sync over it
            if ($this->hasRunningBatch([self::BATCH_NAME])) {
                Session::flash('error', __('forms.errors.sync_already_running'));

                return;
            }
        }

        try {
            // The sync ends as completed for the whole legal entity, so only a completed one can be narrowed to the division
            $query = $this->divisionUuid && $this->syncStatus === JobStatus::COMPLETED->value
                ? ['division_id' => $this->divisionUuid]
                : [];

            $response = EHealth::healthcareService()->getMany($query);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error connecting when getting a healthcare service list');

            return;
        }

        try {
            Repository::healthcareService()->sync(legalEntity(), $response->validate());
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Error while synchronizing healthcare services with eHealth: ',
                __('healthcare-services.error.sync_failed'),
            );

            return;
        }

        // If there are more pages, dispatch a job to handle the rest
        if ($response->isNotLast()) {
            try {
                $user->notify(new SyncNotification('hcs', 'started'));
                $this->dispatchNextSyncJobs($user, $token, $query);
                Session::flash('success', __('healthcare-services.success.sync_started'));
            } catch (Throwable $exception) {
                Log::error('Failed to dispatch HealthcareServiceSync batch', ['exception' => $exception]);

                $user->notify(new SyncNotification('hcs', 'failed'));
            }
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_HEALTHCARE_SERVICE);

            Session::flash('success', __('healthcare-services.success.sync_updated'));
        }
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
            'division_id' => $this->filterDivision
                ? legalEntity()->divisions()->findOrFail($this->filterDivision)->uuid
                : null,
            'speciality_type' => $this->filterSpecialityType,
            'providing_condition' => $this->filterProvidingCondition,
            'category' => $this->filterCategory,
            'type' => $this->filterType,
            'status' => $this->filterStatus,
        ]);

        $this->isEHealthSearch = true;
    }

    /**
     * Rules of the healthcare service search filters.
     *
     * @return array
     */
    protected function filterValidationRules(): array
    {
        return [
            'filterSpecialityType' => ['nullable', 'string', new InDictionary('SPECIALITY_TYPE')],
            'filterCategory' => ['nullable', 'string', new InDictionary('HEALTHCARE_SERVICE_CATEGORIES')],
            'filterType' => ['nullable', 'string', new InDictionary('HEALTHCARE_SERVICE_PHARMACY_DRUGS_TYPES')],
            'filterProvidingCondition' => ['nullable', 'string', new InDictionary('PROVIDING_CONDITION')],
            'filterDivision' => [
                'nullable',
                'integer',
                Rule::exists('divisions', 'id')->where('legal_entity_id', legalEntity()->id)->whereNotNull('uuid'),
            ],
            'filterStatus' => ['nullable', 'string', Rule::in(array_keys(Status::searchableOptions()))],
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
            'filterSpecialityType' => __('healthcare-services.speciality_type'),
            'filterCategory' => __('forms.category'),
            'filterType' => __('forms.type'),
            'filterProvidingCondition' => __('healthcare-services.providing_condition'),
            'filterDivision' => __('forms.division_name'),
            'filterStatus' => __('forms.status.label'),
        ];
    }

    /**
     * Stored healthcare services of the current legal entity, drafts included, that match the filters.
     *
     * @return LengthAwarePaginator
     */
    protected function paginateLocalHealthcareServices(): LengthAwarePaginator
    {
        $query = legalEntity()->healthcareServices()
            ->with(['division', 'category.coding', 'type.coding'])
            ->orderByRaw('COALESCE(ehealth_inserted_at, created_at) DESC')
            ->orderByDesc('created_at');

        if ($this->filterDivision) {
            $query->whereDivisionId($this->filterDivision);
        }

        if (!empty($this->filterSpecialityType)) {
            $query->whereSpecialityType($this->filterSpecialityType);
        }

        if (!empty($this->filterCategory)) {
            $query->forCategory($this->filterCategory);
        }

        if (!empty($this->filterType)) {
            $query->forType($this->filterType);
        }

        if (!empty($this->filterProvidingCondition)) {
            $query->whereProvidingCondition($this->filterProvidingCondition);
        }

        if (!empty($this->filterStatus)) {
            $query->whereStatus($this->filterStatus);
        }

        return $query->paginate(config('pagination.per_page'));
    }

    /**
     * Page of healthcare services found in eHealth by the filters, as the data eHealth returned, without storing it.
     * Drafts exist only locally, so a search doesn't find them.
     *
     * @return LengthAwarePaginator
     */
    protected function searchHealthcareServicesFromEHealth(): LengthAwarePaginator
    {
        $perPage = config('pagination.per_page');
        $page = $this->getPage();
        $healthcareServices = [];
        $total = 0;

        try {
            $response = EHealth::healthcareService()->getMany([
                ...$this->appliedFilters,
                'page' => $page,
                'page_size' => $perPage,
            ]);

            $healthcareServices = array_map(
                static fn(HealthcareServiceDetails $details): HealthcareServiceData => objectMapper()->map($details, HealthcareServiceData::class),
                $response->validate()->all(),
            );
            $total = $response->getPaging()['total_entries'];
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while searching healthcare services');
        } catch (ValidationException) {
            Session::flash('error', __('healthcare-services.error.search_failed'));
        }

        return new LengthAwarePaginator(collect($healthcareServices), $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    /**
     * Get the current synchronization status
     *
     * @return string The synchronization status
     */
    protected function getSyncStatus(): string
    {
        return legalEntity()->getEntityStatus(LegalEntity::ENTITY_HEALTHCARE_SERVICE) ?? '';
    }

    /**
     * Determine if a synchronization process is currently running.
     *
     * @return bool True if a sync process is actively processing, false otherwise.
     */
    protected function isSyncProcessing(): bool
    {
        // Get the sync status only for Healthcare Service
        $this->syncStatus = $this->getSyncStatus();

        // Get the sync status only for Division
        $divisionSyncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_DIVISION);

        // Require the overall synchronization to be completed
        $legalEntitySync = legalEntity()->isSyncBlocked(LegalEntity::ENTITY_HEALTHCARE_SERVICE);

        // Determine if either the Division's sync is in progress
        $divisionSync = $divisionSyncStatus !== JobStatus::COMPLETED->value;

        // Determine if either the Healthcare Service's sync is in progress
        $hcsSync = $this->isEntitySyncIsInProgress($this->syncStatus);

        // Return true if either sync is in progress
        return $legalEntitySync || $divisionSync || $hcsSync;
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

        // Find all the Divisions failed batches for this legal entity and retry them
        $failedBatches = $this->findFailedBatchesByLegalEntity(legalEntity()->id, 'ASC');

        foreach ($failedBatches as $batch) {
            if ($this->baseBatchName($batch->name) === self::BATCH_NAME) {
                Log::info('Resuming Division sync batch: ' . $batch->name . ' id: ' . $batch->id);

                if ($this->restartBatch(
                    $batch,
                    $user,
                    $encryptedToken,
                    legalEntity(),
                    fn() => legalEntity()->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_HEALTHCARE_SERVICE),
                )) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Dispatch next sync jobs for remaining pages.
     *
     * @param  User  $user
     * @param  string  $token
     * @param  array  $query  The filter of the first page, which the next pages keep
     * @return void
     * @throws Throwable
     */
    protected function dispatchNextSyncJobs(User $user, string $token, array $query): void
    {
        // Laravel restores the callback on every batch read. Resolve its recipient only if a job fails.
        $userId = $user->getKey();

        Bus::batch([new HealthcareServiceSync(legalEntity(), page: 2)])
            ->withOption('legal_entity_id', legalEntity()->id)
            ->withOption('token', Crypt::encryptString($token))
            ->withOption('user', $user->withoutRelations())
            ->withOption('sync_entity', LegalEntity::ENTITY_HEALTHCARE_SERVICE)
            ->withOption('query', $query)
            ->catch(static function (Batch $batch, Throwable $exception) use ($userId): void {
                Log::error('Healthcare Service sync batch failed.', [
                    'batch_id' => $batch->id,
                    'exception' => $exception,
                ]);

                User::find($userId)?->notify(new SyncNotification('hcs', 'failed'));
            })
            ->onQueue('sync')
            ->name(self::BATCH_NAME)
            ->dispatch();

        legalEntity()->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_HEALTHCARE_SERVICE);
    }

    public function render(): View
    {
        return view('livewire.division.healthcare-service.healthcare-service-index', [
            'healthcareServices' => $this->healthcareServices,
            'specialityTypes' => collect($this->dictionaries['SPECIALITY_TYPE'])
                ->map(static fn(string $name, string $code): array => ['code' => $code, 'name' => $name])
                ->values()
                ->all(),
        ]);
    }
}
