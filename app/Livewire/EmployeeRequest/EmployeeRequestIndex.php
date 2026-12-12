<?php

declare(strict_types=1);

namespace App\Livewire\EmployeeRequest;

use App\Auth\EHealth\Services\TokenStorage;
use App\Jobs\EmployeeAccountsSync;
use App\Jobs\EmployeeDetailsUpsert;
use App\Repositories\Repository;
use App\Exceptions\EHealth\EHealthConnectionException;
use Auth;
use Exception;
use Throwable;
use App\Models\User;
use App\Enums\JobStatus;
use Illuminate\Bus\Batch;
use App\Models\LegalEntity;
use Livewire\WithPagination;
use App\Classes\eHealth\EHealth;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Crypt;
use App\Enums\Employee\RequestStatus;
use App\Jobs\EmployeeRequestsSyncAll;
use Illuminate\Support\Facades\Session;
use App\Traits\BatchLegalEntityQueries;
use App\Models\Employee\EmployeeRequest;
use App\Livewire\Employee\EmployeeComponent;
use App\Livewire\Employee\Concerns\DeletesEmployeeRequestDraft;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Notifications\EmployeeRequestSyncCompleted;
use App\Services\Employee\EmployeeRequestProcessor;
use App\Exceptions\EHealth\EHealthException;
use App\Notifications\SyncNotification;

class EmployeeRequestIndex extends EmployeeComponent
{
    use WithPagination;
    use BatchLegalEntityQueries;
    use DeletesEmployeeRequestDraft;

    public string $search = '';
    public string $requestId = '';
    public string $status = '';

    /**
     * Represents the current synchronization status for the component.
     *
     * @var string
     */
    public string $syncStatus = '';

    private LegalEntity $legalEntity;

    /**
     * Index ACL flags for the Blade view (authorization lives in EmployeeRequestPolicy).
     *
     * @return array{
     *     request_view: bool,
     *     request_write: bool,
     *     request_delete: bool,
     *     employee_view: bool,
     *     employee_write: bool,
     *     employee_deactivate: bool
     * }
     */
    #[Computed]
    public function indexPermissions(): array
    {
        $user = Auth::user();

        return [
            'request_view' => $user->can('viewAny', EmployeeRequest::class),
            'request_write' => $user->can('create', EmployeeRequest::class),
            'request_delete' => $user->can('create', EmployeeRequest::class),
            'employee_view' => false,
            'employee_write' => false,
            'employee_deactivate' => false,
        ];
    }

    #[Computed]
    public function isSync(): bool
    {
        return $this->isSyncProcessing();
    }

    /**
     * Get the synchronization status of the employee request.
     *
     * @return string The current sync status
     */
    protected function getSyncStatus(): string
    {
        return legalEntity()?->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST) ?? '';
    }

    /**
     * A queued batch blocks the sync button even before its worker updates the status.
     *
     * @return bool True if a sync process is actively processing, false otherwise.
     */
    protected function isSyncProcessing(): bool
    {
        // Set the sync status only for EmployeeRequest
        $this->syncStatus = $this->getSyncStatus();

        return $this->legalEntity->isSyncBlocked(LegalEntity::ENTITY_EMPLOYEE_REQUEST)
            || $this->isEmployeeRequestSyncRunning($this->legalEntity->id);
    }

    public function boot(): void
    {
        $this->legalEntity = legalEntity();

        // This will ensure that the 'isSync' computed property is not cached between requests
        unset($this->isSync);
    }

    public function mount(LegalEntity $legalEntity): void
    {
        $this->authorize('viewAny', EmployeeRequest::class);

        $this->legalEntity = $legalEntity;

        $this->loadDictionaries();

        $this->syncStatus = $this->getSyncStatus();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    /**
     * Synchronize a pending request and report eHealth errors to the current user.
     *
     * @param  int  $requestId
     * @param  EmployeeRequestProcessor  $processor
     * @return void
     */
    public function syncOne(int $requestId, EmployeeRequestProcessor $processor): void
    {
        Log::info("[SyncOne] Started for Request ID: {$requestId}");

        $localRequest = EmployeeRequest::with(['revision', 'employee', 'party', 'division'])
            ->where('legal_entity_id', legalEntity()->id)
            ->find($requestId);

        if (!$localRequest) {
            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.employee_request_not_found'),
                'type' => 'error',
            ]);

            return;
        }

        if (Auth::user()->cannot('viewAny', EmployeeRequest::class)) {
            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.employee_request_forbidden'),
                'type' => 'error',
            ]);

            return;
        }

        if (!$localRequest->isPendingEhealth()) {
            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.employee_request_not_pending'),
                'type' => 'warning',
            ]);

            return;
        }

        try {
            $result = $processor->syncSinglePendingRequest($localRequest, legalEntity());

            $type = match ($result['outcome']) {
                EmployeeRequestProcessor::OUTCOME_APPROVED => 'success',
                EmployeeRequestProcessor::OUTCOME_PENDING,
                EmployeeRequestProcessor::OUTCOME_REJECTED,
                EmployeeRequestProcessor::OUTCOME_EXPIRED => 'info',
                default => 'error',
            };

            $this->dispatch('flashMessage', [
                'message' => $result['message'],
                'type' => $type,
            ]);

            $appliedEmployee = $localRequest->refresh()->employee;
            if ($result['outcome'] === EmployeeRequestProcessor::OUTCOME_APPROVED && $appliedEmployee) {
                $this->syncEmployeeData($appliedEmployee);
            }

            unset($this->requests);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $this->reportSyncError($exception, "Error while syncing employee request {$requestId}");
        } catch (Exception $e) {
            Log::error('[SyncOne] ERROR: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.employee_request_failed', ['error' => $e->getMessage()]),
                'type' => 'error',
            ]);
        }
    }

    /**
     * Start or resume manual synchronization without overlapping another manual or daily start.
     *
     * @param  EmployeeRequestProcessor  $processor
     * @return void
     * @throws Throwable
     */
    public function sync(EmployeeRequestProcessor $processor): void
    {
        if (Auth::user()->cannot('viewAny', EmployeeRequest::class)) {
            session()->flash('error', __('У вас немає дозволу на синхронізацію заявок'));

            return;
        }

        // Acquire a lock to prevent overlapping manual syncs for the same legal entity
        $lock = $this->employeeRequestSyncLock($this->legalEntity->id);

        if (!$lock->get()) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        try {
            $this->startManualSync($processor);
        } finally {
            $lock->release();
        }
    }

    /**
     * Check for active batches before resuming a failed sync or fetching the first page.
     * Process the first page synchronously and queue the rest only after a successful response.
     * Queue local account recovery even when the last page has no pending details.
     *
     * @param  EmployeeRequestProcessor  $processor
     * @return void
     * @throws Throwable
     */
    protected function startManualSync(EmployeeRequestProcessor $processor): void
    {
        if ($this->isSyncProcessing()) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        $names = $this->employeeRequestBatchNames($this->legalEntity->id);

        $user = Auth::user();

        $token = session()->get(config('ehealth.api.oauth.bearer_token'));

        // Try to resume previous sync if it was paused or failed
        if ($this->syncStatus === JobStatus::PAUSED->value || $this->syncStatus === JobStatus::FAILED->value) {

            if ($this->resumeSynchronization($user, $token)) {
                $user->notify(new SyncNotification('employee_request', 'resumed'));

                return;
            }

            // The failed batch could have been restarted by a concurrent request, so don't start a full sync over it
            if ($this->isEmployeeRequestSyncRunning($this->legalEntity->id)) {
                Session::flash('error', __('forms.errors.sync_already_running'));

                return;
            }
        }

        // Notify start
        $user->notify(new SyncNotification('employee_request', 'started'));

        try {
            // 1. Synchronous request for Page 1
            $response = EHealth::employeeRequest()->getMany(['edrpou' => legalEntity()->edrpou]); // Page 1 is default
            $processor->processBatch($response->validate(), $this->legalEntity);

            $hasMorePages = $response->isNotLast();
            $canReadEmployeeDetails = \in_array(EmployeeDetailsUpsert::SCOPE_REQUIRED, app(TokenStorage::class)->getTokenScopes(), true);

            $nextJob = $hasMorePages
                ? new EmployeeRequestsSyncAll(legalEntity: $this->legalEntity, page: 2, nextEntity: null)
                : $this->getEmployeeRequestSyncDetailsJob($this->legalEntity, null, $canReadEmployeeDetails);

            if ($nextJob === null && Repository::employee()->isAccountSyncNeeded($this->legalEntity)) {
                $nextJob = new EmployeeAccountsSync($this->legalEntity);
            }

            if ($nextJob !== null) {
                // A fast worker may complete the batch before dispatch returns.
                $this->legalEntity->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_EMPLOYEE_REQUEST);

                Bus::batch([$nextJob])
                    ->withOption('legal_entity_id', $this->legalEntity->id)
                    ->withOption('token', Crypt::encryptString($token))
                    ->withOption('user', $user)
                    ->withOption('can_read_employee_details', $canReadEmployeeDetails)
                    ->withOption('sync_entity', LegalEntity::ENTITY_EMPLOYEE_REQUEST)
                    ->catch(callback: function (Batch $batch, Throwable $e) use ($user) {
                        $message = __('employees.sync.failed');
                        Log::error('EmployeeRequest sync batch failed.', ['batch_id' => $batch->id, 'exception' => $e]);
                        $user->notify(new EmployeeRequestSyncCompleted($message, 'error'));
                    })
                    ->onQueue('sync')
                    ->name($hasMorePages ? $names['list'] : $names['details'])
                    ->dispatch();
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $this->legalEntity->setEntityStatus(JobStatus::FAILED, LegalEntity::ENTITY_EMPLOYEE_REQUEST);

            $this->reportSyncError($exception, 'Error while syncing the first page of employee requests');

            return;
        } catch (Throwable $e) {
            Log::error('Employee request sync failed while processing the first page.', [
                'legal_entity_id' => $this->legalEntity->id,
                'exception_type' => $e::class,
                'error_code' => $e->getCode(),
            ]);
            $this->legalEntity->setEntityStatus(JobStatus::FAILED, LegalEntity::ENTITY_EMPLOYEE_REQUEST);

            $this->dispatch('flashMessage', ['message' => __('employees.sync.failed'), 'type' => 'error']);

            return;
        }

        if ($nextJob !== null) {
            $message = __('Сторінка 1 оброблена. Решта завантажується фоново.');

            // Force refresh of the table
            $this->resetPage();
        } else {
            $this->legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_EMPLOYEE_REQUEST);

            $message = __('Немає нових заявок для синхронізації');
        }

        $this->dispatch('flashMessage', [
            'message' => $message,
            'type' => 'success'
        ]);
    }

    /**
     * Deliver the eHealth handler's message through the layout listener exactly once.
     *
     * @param  EHealthException|EHealthConnectionException  $exception
     * @param  string  $logMessage
     * @return void
     */
    protected function reportSyncError(EHealthException|EHealthConnectionException $exception, string $logMessage): void
    {
        $exception->handle($logMessage);

        $this->dispatch('flashMessage', [
            'message' => Session::pull('error', __('employees.sync.failed')),
            'type' => 'error',
        ]);
    }

    /**
     * Resume a failed daily or manual synchronization for a user with the provided token.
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

        // Include the daily sync batch created by the login listener.
        $names = $this->employeeRequestBatchNames($this->legalEntity->id);

        // Find all the EmployeeRequests failed batches for this legal entity and retry them
        $failedBatches = $this->findFailedBatchesByLegalEntity(legalEntity()->id, 'ASC');

        foreach ($failedBatches as $batch) {
            if (\in_array($this->baseBatchName($batch->name), $names, true)) {
                Log::info('Resuming EmployeeRequest sync batch: ' . $batch->name . ' id: ' . $batch->id);

                if ($this->restartBatch(
                    $batch,
                    $user,
                    $encryptedToken,
                    legalEntity(),
                    fn () => legalEntity()?->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_EMPLOYEE_REQUEST)
                )) {
                    $this->dispatch('flashMessage', [
                        'message' => __('forms.success.sync_resumed'),
                        'type' => 'success'
                    ]);

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Fetches the paginated list of all requests.
     * English annotations used as requested.
     */
    #[Computed]
    public function requests(): LengthAwarePaginator
    {
        return EmployeeRequest::query()
            ->with(['party', 'division', 'revision'])
            ->where('legal_entity_id', legalEntity()->id)
            ->whereHas('revision')
            ->when($this->search, fn ($query) => $query->searchByFullName($this->search))
            ->when($this->requestId !== '', fn ($query) => $query->searchByRequestId($this->requestId))
            ->when($this->status !== '', function ($query) {
                match ($this->status) {
                    RequestStatus::FILTER_DRAFT => $query->localDraft(),
                    RequestStatus::NEW->value => $query->pendingEhealth(),
                    default => $query->where('status', $this->status),
                };
            })
            ->orderByRaw('COALESCE(inserted_at, created_at) DESC')
            ->paginate(20);
    }

    public function render(): object
    {
        return view('livewire.employee-request.employee-request-index', [
            'requests' => $this->requests,
            'statuses' => RequestStatus::filterChoices(),
            'dictionaries' => $this->dictionaries,
        ]);
    }
}
