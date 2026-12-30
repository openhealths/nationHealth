<?php

declare(strict_types=1);

namespace App\Livewire\LegalEntity\Connections;

use Throwable;
use Exception;
use App\Models\User;
use App\Core\Arr;
use App\Enums\JobStatus;
use Illuminate\Bus\Batch;
use App\Models\Connection;
use App\Models\LegalEntity;
use App\Jobs\CompleteSync;
use App\Jobs\ConnectionSync;
use Livewire\WithPagination;
use Livewire\Attributes\Title;
use Livewire\Attributes\Locked;
use App\Classes\eHealth\EHealth;
use App\Repositories\Repository;
use App\Exceptions\Signature\SignatureException;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Session;
use App\Notifications\SyncNotification;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\WatchesEntitySync;
use App\Enums\LegalEntity\ConnectionStatus;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Classes\eHealth\Api\Connection as ConnectionApi;
use App\Livewire\LegalEntity\Connections\Form\ConnectionForm;

class LegalEntityConnectionIndex extends LegalEntityConnectionComponent
{
    use BatchLegalEntityQueries;
    use WatchesEntitySync;
    use WithPagination;

    /**
     * Represents the current synchronization status for the component.
     *
     * @var string
     */
    public string $syncStatus = '';

    /**
     * @var object|null
     */
    public ?object $file = null;

    public const string BATCH_NAME = 'ConnectionSync';

    public const string BATCH_SUBNAME = 'ConnectionClientSync';

    protected const string SYNC_ENTITY = LegalEntity::ENTITY_CONNECTION;
    protected const string SYNC_MODEL = Connection::class;

    public bool $showSignatureModal = false;

    public ConnectionForm $form;

    #[Computed]
    public function isSync(): bool
    {
        return $this->isSyncProcessing();
    }

    #[Locked]
    public array $dataToSign = [
        'client_id' => '',
        'redirect_uri' => ''
    ];

    /**
     * Retrieves paginated connections for the current legal entity.
     *
     * @return LengthAwarePaginator
     */
    #[Computed]
    public function connections(): LengthAwarePaginator
    {
        $connections = Connection::with(['legalEntity', 'client'])
            ->where('legal_entity_id', $this->legalEntityId)
            ->get();

        // Pagination
        $perPage = config('pagination.per_page');
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $currentItems = $connections->slice(($currentPage - 1) * $perPage, $perPage)->values();

        return new LengthAwarePaginator(
            $currentItems,
            $connections->count(),
            $perPage,
            $currentPage,
            ['path' => route('connection.index', [$this->legalEntityId])]
        );
    }

    /**
     * Get the synchronization status of the connection request.
     *
     * @return string The current sync status
     */
    protected function getSyncStatus(): string
    {
        return $this->legalEntity?->getEntityStatus(LegalEntity::ENTITY_CONNECTION) ?? '';
    }

    /**
    * Determine if a synchronization process is currently running.
    *
     * @return bool True if a sync process is actively processing, false otherwise.
    */
    protected function isSyncProcessing(): bool
    {
        // Set the sync status only for Connection
        $this->syncStatus = $this->getSyncStatus();

        return $this->legalEntity?->isSyncBlocked(LegalEntity::ENTITY_CONNECTION) ?? false;
    }

    protected function syncOrganization(): LegalEntity
    {
        return $this->legalEntity;
    }

    public function mount(LegalEntity $legalEntity, ?Connection $connection = null): void
    {
        parent::mount($legalEntity);

        // Set the sync status for Connection
        $this->syncStatus = $this->getSyncStatus();
    }

    public function create(string $clientUuid): void
    {
        if (Auth::user()->cannot('create', Connection::class)) {
            session()->flash('error', __('legal-entity-connection.policy.restrict.create'));

            return;
        }

        $this->form->clientUuid = $clientUuid;
        $this->form->validate($this->form->rulesForClientId());

        $this->dataToSign = [
            'client_id' => $this->form->clientUuid,
            'redirect_uri' => ConnectionApi::redirectUri()
        ];

        $this->showSignatureModal = true;
    }

    public function sign(string $keyContainer = '', string $password = '')
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        if (Auth::user()->cannot('create', Connection::class)) {
            session()->flash('error', __('legal-entity-connection.policy.restrict.create'));

            return;
        }

        $validated = $this->form->validate($this->form->rulesForSign(skipTaxIdValidation: true));

        try {
            $signedData = signatureService()->signData(
                $this->dataToSign,
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->tax_id
            );
        } catch (SignatureException $exception) {
            $exception->handle('Error when signing connection data');

            return;
        } catch (Throwable $err) {
            Log::error('Failed to sign connection data.', ['exception' => $err]);
            session()->flash('error', $err->getMessage());

            return;
        }

        // Handle errors from encrypted data
        if (isset($signedData['errors'])) {
            $this->dispatchErrorMessage($signedData['errors']);

            Log::channel('e_health_errors')->error(self::class . ':createConnection', ['error' => $signedData['errors']]);

            session()->flash('error', __('forms.signature_validation_error'));

            return;
        }

        $this->showSignatureModal = false;

        try {
            $response = EHealth::connection()->createConnection($signedData);

            $connectionData = $response->validate();
        } catch (EHealthResponseException $err) {
            $code = $err->getCode();
            $errorMessage = $err->getDetails()['error']['message'] ?? ($err->getMessage() ?? __('errors.ehealth.messages.server_error'));

            Log::channel('e_health_errors')->error(self::class . ':syncConnections', ['error' => $errorMessage]);

            $code === 409
                ? session()->flash('error', __('legal-entity-connection.sync.error.already_exist'))
                : session()->flash('error', $errorMessage);

            return;
        } catch (EHealthValidationException $err) {
            Log::channel('e_health_errors')->error(self::class . ':syncConnections', ['error' => $err->getDetails()]);

            session()->flash('error', __('errors.ehealth.messages.validation_error'));

            return;
        }

        if (!Repository::legalEntity()->syncConnections([$connectionData], $this->legalEntity, ConnectionStatus::PENDING)) {
            return;
        }

        $connection = Connection::whereUuid($connectionData['uuid'])->first();

        try {
            DB::transaction(function () use ($connectionData, $connection) {
                Repository::legalEntity()->updateLegalEntitySecret($connection->legalEntity, $connectionData['secret']);
            });
        } catch (Throwable $err) {
            Log::error('Connection creation: cannot update client secret for Legal Entity: ', ['legalEntity' => $connection->legalEntity->id]);

            session()->flash('error', __('Помилка збереження токену (secret) для закладу'));

            return;
        }

        // This (all below) should be done accordingly TZ (3.31.2.3)
        $connectionsData = $this->getClientConnections();

        if (!$connectionsData) {
            return;
        }

        // If connection was successful, the connection uuid should exist in the eHealth system.
        $isSuccessfulConnect = \in_array($connection->uuid, array_column($connectionsData['responseData'], 'uuid'), true);

        if ($isSuccessfulConnect) {
            $connection->update(['status' => ConnectionStatus::ACTIVE->value]);
        }

        return $isSuccessfulConnect
           ? redirect()->route('connection.show', [$this->legalEntity ?? legalEntity(), $connection->id])->with('success', __('legal-entity-connection.connection_established'))
           : redirect()->route('connection.show', [$this->legalEntity ?? legalEntity(), $connection->id])->with('error', __('legal-entity-connection.connection_error'));
    }

    /**
     * Synchronize all the Connections with stored ones on the eHealths side
     *
     * @return void
     * @throws Exception|EHealthResponseException|EHealthValidationException
     */
    public function sync(): void
    {
        $user = Auth::user();

        if ($user->cannot('sync', Connection::class)) {
            Session::flash('error', __('legal-entity-connection.policy.restrict.sync'));

            return;
        }

        if ($this->isSyncProcessing()) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        $token = Session::get(config('ehealth.api.oauth.bearer_token'));

        // Try to resume previous sync if it was paused or failed
        if ($this->syncStatus === JobStatus::PAUSED->value || $this->syncStatus === JobStatus::FAILED->value) {

            if ($this->resumeSynchronization($user, $token)) {
                $user->notify(new SyncNotification('connection', 'resumed'));

                return;
            }

            // The failed batch could have been restarted by a concurrent request, so don't start a full sync over it
            if ($this->hasRunningBatch([self::BATCH_NAME, self::BATCH_SUBNAME])) {
                Session::flash('error', __('forms.errors.sync_already_running'));

                return;
            }
        }

        if (!Repository::legalEntity()->setConnectionSyncStatus($this->legalEntity, false)) {
            return;
        }

        $connections = $this->getClientConnections();

        if (!$connections) {
            return;
        }

        $response = $connections['response'];

        if (!Repository::legalEntity()->syncConnections($connections['responseData'], $this->legalEntity)) {
            return;
        }

        // If connections fit in one page, mark the sync as complete
        if (!$response->isNotLast() && !Repository::legalEntity()->setConnectionSyncStatus($this->legalEntity)) {
            return;
        }

        $isJobsStarted = false;

        if ($response->isNotLast()) {
            $this->legalEntity->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_CONNECTION);

            try {
                Bus::batch([new ConnectionSync($this->legalEntity, nextEntity: new CompleteSync($this->legalEntity), page: 2)])
                    ->withOption('legal_entity_id', $this->legalEntityId)
                    ->withOption('token', Crypt::encryptString($token))
                    ->withOption('user', $user)
                    ->withOption('sync_entity', LegalEntity::ENTITY_CONNECTION)
                    ->catch(function (Batch $batch, Throwable $exception) use ($user) {
                        Log::error('Connection Client sync batch failed.', [
                            'batch_id' => $batch->id,
                            'exception' => $exception
                        ]);

                        $user->notify(new SyncNotification('connection', 'failed'));
                    })
                    ->onQueue('sync')
                    ->name(self::BATCH_NAME)
                    ->dispatch();
            } catch (Throwable $exception) {
                $this->legalEntity->setEntityStatus(JobStatus::FAILED, LegalEntity::ENTITY_CONNECTION);

                unset($this->isSync);

                throw $exception;
            }

            $isJobsStarted = true;

            $user->notify(new SyncNotification('connection', 'started'));
        } elseif (!empty($connections['responseData'])) {
            // Client synchronization
            if (\count($connections['responseData']) === 1) {
                $clientUuid = Arr::get($connections, 'responseData.0.client_uuid', null);

                if (!$this->syncSingleClient($clientUuid)) {
                    return;
                }
            } else {
                try {
                    $this->dispatchNextSyncJobs($user, $token, $this->legalEntity);
                } catch (Throwable $exception) {
                    $this->legalEntity->setEntityStatus(JobStatus::FAILED, LegalEntity::ENTITY_CONNECTION);

                    unset($this->isSync);

                    Log::error('Failed to dispatch Connection Client sync batch', ['exception' => $exception]);

                    $user->notify(new SyncNotification('connection_client', 'failed'));

                    session()->flash('error', __('legal-entity-connection.sync.error.client_fail'));

                    return;
                }

                $isJobsStarted = true;
            }
        }

        if (!$isJobsStarted) {
            $this->legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_CONNECTION);
        }

        unset($this->isSync);

        $isJobsStarted
            ? Session::flash('success', __('legal-entity-connection.sync.started'))
            : session()->flash('success', __('legal-entity-connection.sync.success_many'));
    }

    /**
     * Dispatch next sync jobs for connection clients.
     *
     * @param  User  $user
     * @param  string  $token
     * @param  LegalEntity  $legalEntity
     * @return void
     * @throws Throwable
     */
    protected function dispatchNextSyncJobs(User $user, string $token, LegalEntity $legalEntity): void
    {
        $legalEntity->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_CONNECTION);

        Bus::batch([$this->getConnectionClientsDataJob($legalEntity, new CompleteSync($legalEntity))])
            ->withOption('legal_entity_id', $legalEntity->id)
            ->withOption('token', Crypt::encryptString($token))
            ->withOption('user', $user)
            ->withOption('sync_entity', LegalEntity::ENTITY_CONNECTION)
            ->catch(function (Batch $batch, Throwable $exception) use ($user) {
                Log::error('Connection Client sync batch failed.', [
                    'batch_id' => $batch->id,
                    'exception' => $exception
                ]);

                $user->notify(new SyncNotification('connection_client', 'failed'));
            })
            ->onQueue('sync')
            ->name(self::BATCH_SUBNAME)
            ->dispatch();

        $user->notify(new SyncNotification('connection_client', 'started'));
    }

    /**
    * Resume the synchronization process for a user with the provided token.
    *
    * This method handles the continuation of a previously initiated synchronization
    * operation for a specific user using an authentication or session token.
    *
     * @param  User  $user  The user instance for whom synchronization should be resumed
     * @param  string  $token  The authentication or session token used to resume the sync process
     * @return bool
    */
    protected function resumeSynchronization(User $user, string $token): bool
    {
        $encryptedToken = Crypt::encryptString($token);

        // Find failed connection batches for this legal entity and retry them.
        $failedBatches = $this->findFailedBatchesByLegalEntity($this->legalEntityId, 'ASC');

        foreach ($failedBatches as $batch) {
            if (\in_array($this->baseBatchName($batch->name), [self::BATCH_NAME, self::BATCH_SUBNAME], true)) {
                try {
                    $isResumed = DB::transaction(function () use ($batch, $user, $encryptedToken) {
                        $pendingJobs = $this->extractPendingJobsFromBatches($batch);

                        if (empty($pendingJobs)) {
                            return false;
                        }

                        Log::info('Resuming Connection sync batch: ' . $batch->name . ' id: ' . $batch->id);

                        $this->legalEntity->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_CONNECTION);

                        $this->restartFailedBatch($user, $batch, $encryptedToken, $this->legalEntity, $pendingJobs);

                        return true;
                    });
                } catch (Throwable $exception) {
                    $this->legalEntity->setEntityStatus(JobStatus::FAILED, LegalEntity::ENTITY_CONNECTION);

                    unset($this->isSync);

                    throw $exception;
                }

                if (!$isResumed) {
                    continue;
                }

                unset($this->isSync);

                $this->dispatch('flashMessage', [
                    'message' => __('forms.success.sync_resumed'),
                    'type' => 'success'
                ]);

                return true;
            }
        }

        return false;
    }

    #[Title('Зв\'язки МІС та СГуСОЗ')]
    public function render()
    {
        return view('livewire.legal-entity.connection.connection-index', [
            'connections' => $this->connections(),
        ]);
    }
}
