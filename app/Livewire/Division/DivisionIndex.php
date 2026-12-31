<?php

declare(strict_types=1);

namespace App\Livewire\Division;

use Throwable;
use Exception;
use App\Models\User;
use App\Enums\JobStatus;
use App\Models\Division;
use App\Repositories\Repository;
use App\Dto\Division\DivisionGetMany as DivisionListData;
use Illuminate\Bus\Batch;
use App\Jobs\DivisionSync;
use Illuminate\Support\Str;
use Illuminate\Support\Collection;
use App\Models\LegalEntity;
use Livewire\WithPagination;
use App\Classes\eHealth\EHealth;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Session;
use App\Notifications\SyncNotification;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\WatchesEntitySync;
use App\Livewire\Division\Trait\HasAction;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;

class DivisionIndex extends DivisionComponent
{
    use BatchLegalEntityQueries;
    use WithPagination;
    use HasAction;
    use WatchesEntitySync;

    protected const string BATCH_NAME = 'DivisionSync';
    protected const string SYNC_ENTITY = LegalEntity::ENTITY_DIVISION;
    protected const string SYNC_MODEL = Division::class;

    /**
     * Represents the current synchronization status for the component.
     *
     * @var string
     */
    public string $syncStatus = '';

    public bool $isFiltersApplied = false;

    #[Computed]
    public function isSync(): bool
    {
        return $this->isSyncProcessing();
    }

    /**
     * Get the current synchronization status
     *
     * @return string The synchronization status
     */
    protected function getSyncStatus(): string
    {
        return legalEntity()?->getEntityStatus(LegalEntity::ENTITY_DIVISION) ?? '';
    }

    /**
     * Determine if a synchronization process is currently running.
     *
     * @return bool True if a sync process is actively processing, false otherwise.
     */
    protected function isSyncProcessing(): bool
    {
        // Get the sync status only for Division
        $this->syncStatus = $this->getSyncStatus();

        // Require the overall synchronization to be completed
        $legalEntitySync = legalEntity()?->isSyncBlocked(LegalEntity::ENTITY_DIVISION) ?? false;

        // Determine if either the Division's sync is in progress
        $divisionSync = $this->isEntitySyncIsInProgress($this->syncStatus);

        // Return true if either sync is in progress
        return $legalEntitySync || $divisionSync;
    }

    public function boot(): void
    {
        // This will ensure that the 'isSync' computed property is not cached between requests
        unset($this->isSync);
    }

    /**
     * Load the division dictionary and initialize the search filters.
     *
     * @param LegalEntity|null $legalEntity
     * @return void
     */
    public function mount(?LegalEntity $legalEntity = null): void
    {
        $this->setDictionary();

        $this->syncStatus = $this->getSyncStatus();
        $this->divisionForm->typeFilter = Division::getValidDivisionTypes();
    }

    /**
     * Validate the selected division UUIDs and apply the filters.
     *
     * @return void
     * @throws ValidationException
     */
    public function search(): void
    {
        $this->divisionForm->validateByUuidSearch();

        $this->resetPage();
        $this->isFiltersApplied = true;
    }

    /**
     * Restore the default search filters and clear their validation errors.
     *
     * @return void
     */
    public function resetFilters(): void
    {
        $this->divisionForm->reset('searchByName', 'searchByUuid', 'statusFilter');
        $this->divisionForm->typeFilter = Division::getValidDivisionTypes();
        $this->divisionForm->resetErrorBag('searchByUuid.*');

        $this->isFiltersApplied = false;

        $this->resetPage();
    }

    /**
     * Return the current legal entity's divisions with the active filters and pagination.
     *
     * @return LengthAwarePaginator
     */
    #[computed]
    public function divisions(): LengthAwarePaginator
    {
        $divisions = collect();

        $divisions = legalEntity()
            ?->divisions()
            ->orderBy('uuid')
            ->get();

        if ($this->isFiltersApplied) {
            // Filter by type
            if (!empty($this->divisionForm->typeFilter)) {
                $divisions = $divisions->filter(
                    fn (Division $item) => \in_array($item->type, $this->divisionForm->typeFilter, true)
                );
            }

            // Filter by status
            if (!empty($this->divisionForm->statusFilter)) {
                $divisions = $divisions->filter(function (Division $item) {
                    return \in_array($item->status->value, $this->divisionForm->statusFilter, true);
                });
            }

            // Search name
            if (!empty($this->divisionForm->searchByName)) {
                $searchTerm = Str::lower(trim($this->divisionForm->searchByName));

                $divisions = $divisions->filter(function (Division $item) use ($searchTerm) {
                    $divisionName = Str::lower($item->name);

                    return Str::contains($divisionName, $searchTerm);
                });
            }

            // Search by division's uuid
            if (!empty($this->divisionForm->searchByUuid)) {

                $divisions = $divisions->filter(function (Division $item) {
                    return in_array($item->uuid, $this->divisionForm->searchByUuid, true);
                });
            }
        }

        // Pagination
        $perPage = config('pagination.per_page');
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $currentItems = $divisions->slice(($currentPage - 1) * $perPage, $perPage)->values();

        return new LengthAwarePaginator(
            $currentItems,
            $divisions->count(),
            $perPage,
            $currentPage,
            ['path' => request()->url()]
        );
    }

    /**
     * Resets the pagination when the search term is updated.
     *
     * It ensures that when a user starts searching, the pagination
     * is reset to the first page to show the most relevant results.
     *
     * @return void
     */
    public function updatingDivisionFormSearch(): void
    {
        $this->resetPage();
    }

    /**
     * Synchronize all the Divisions with stored on the eHealths side
     *
     * @return void
     * @throws Exception|EHealthResponseException|EHealthValidationException
     */
    public function sync(): void
    {
        if (Auth::user()->cannot('viewAny', Division::class)) {
            Session::flash('error', __('divisions.policy.deny.sync'));

            return;
        }

        if ($this->isSyncProcessing()) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        $user = Auth::user();
        $token = session()->get(config('ehealth.api.oauth.bearer_token'));

        // Try to resume previous sync if it was paused or failed
        if ($this->syncStatus === JobStatus::PAUSED->value || $this->syncStatus === JobStatus::FAILED->value) {

            if ($this->resumeSynchronization($user, $token)) {
                Session::flash('success', __('forms.success.sync_resumed'));

                $user->notify(new SyncNotification('division', 'resumed'));

                return;
            }

            // The failed batch could have been restarted by a concurrent request, so don't start a full sync over it
            if ($this->hasRunningBatch([self::BATCH_NAME])) {
                Session::flash('error', __('forms.errors.sync_already_running'));

                return;
            }
        }

        try {
            $response = EHealth::division()->getMany(query: [
                'page' => 1,
                'page_size' => config('ehealth.api.page_size_max'),
            ]);

            $validated = $response->validate();
            $divisions = propertyObjectMapper()
                ->map(new Collection(['divisions' => $validated]), DivisionListData::class);

            Repository::division()->saveDivisionsList($divisions, legalEntity());
        } catch (EHealthResponseException $err) {
            Log::channel('e_health_errors')->error(self::class . ':createDivision', ['error' => $err->getDetails()]);
            session()->flash('error', __('errors.ehealth.messages.server_error'));

            return;
        } catch (EHealthValidationException $err) {
            Log::channel('e_health_errors')->error(self::class . ':createDivision', ['error' => $err->getDetails()]);

            session()->flash('error', __('errors.ehealth.messages.server_error'));

            return;
        } catch (Throwable $err) {
            Log::channel('db_errors')->error(static::class . ': [syncDivisions]: ', ['error' => $err->getMessage()]);

            session()->flash('error', __('divisions.request.sync.errors.fail'));

            return;
        }

        // If there are more pages, dispatch a job to handle the rest
        if ($response->isNotLast()) {
            $batch = Bus::batch([
                new DivisionSync(
                    legalEntity: legalEntity(),
                    page: 2,
                    standalone: true, // Sync only divisions (without healthcare services)
                    nextEntity: null
                )
            ])
                ->withOption('legal_entity_id', legalEntity()->id)
                ->withOption('token', Crypt::encryptString($token))
                ->withOption('user', $user)
                ->withOption('sync_entity', LegalEntity::ENTITY_DIVISION)
                ->catch(callback: function (Batch $batch, Throwable $e) use ($user) {
                    Log::error('Division sync batch failed.', [
                        'batch_id' => $batch->id,
                        'exception' => $e
                    ]);

                    $user->notify(new SyncNotification('division', 'failed'));
                })
                ->onQueue('sync')
                ->name(self::BATCH_NAME);

            $this->dispatchSyncBatch($batch, self::SYNC_ENTITY);
            $user->notify(new SyncNotification('division', 'started'));
            session()->flash('success', __('Синхронізація запущена у фоновому режимі'));
        } else {
            legalEntity()?->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_DIVISION);

            session()->flash('success', __('Інформацію успішно оновлено'));
        }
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
                    fn () => legalEntity()?->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_DIVISION)
                )) {
                    return true;
                }
            }
        }

        return false;
    }

    public function render(): View
    {
        return view('livewire.division.division-index', ['divisions' => $this->divisions]);
    }
}
