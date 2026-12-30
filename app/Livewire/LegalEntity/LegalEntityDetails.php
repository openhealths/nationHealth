<?php

declare(strict_types=1);

namespace App\Livewire\LegalEntity;

use Throwable;
use stdClass;
use App\Models\User;
use App\Enums\Status;
use App\Enums\JobStatus;
use App\Traits\FormTrait;
use App\Traits\WatchesEntitySync;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use App\Classes\eHealth\EHealth;
use App\Enums\LegalEntity\States;
use Livewire\Attributes\Computed;
use Illuminate\Bus\BatchRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use App\Enums\LegalEntity\EdrStates;
use Illuminate\Support\Facades\Crypt;
use App\Repositories\PhoneRepository;
use App\Notifications\SyncNotification;
use Illuminate\Support\Facades\Session;
use App\Repositories\AddressRepository;
use App\Traits\BatchLegalEntityQueries;
use App\Auth\EHealth\Services\TokenStorage;
use Spatie\Permission\PermissionRegistrar;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Livewire\LegalEntity\LegalEntity as LegalEntityComponent;

class LegalEntityDetails extends LegalEntityComponent
{
    use BatchLegalEntityQueries;
    use FormTrait;
    use WatchesEntitySync;

    protected const string BATCH_NAME = 'FirstLoginSync';
    protected const string SYNC_ENTITY = '';

    public array $edrStatuses = [];

    public array $edrLegalForms = [];

    public array $mainKVED = [];

    public array $additionalKVEDs = [];

    /**
     * Represents the current synchronization status for the component.
     *
     * @var string
     */
    public string $syncStatus = '';

    /**
     * Get the synchronization status of the declarations
     *
     * @return string The current sync status
     */
    protected function getSyncStatus(): string
    {
        return legalEntity()?->getEntityStatus() ?? '';
    }

    #[Computed]
    public function isSync(): bool
    {
        return $this->isSyncProcessing();
    }

    /**
     * Determine if a synchronization process is currently running.
     *
     * @return bool True if a sync process is actively processing, false otherwise.
     */
    protected function isSyncProcessing(): bool
    {
        // Get the sync status for whole Legal Entity
        $this->syncStatus = $this->getSyncStatus();

        // Determine if either the Legal Entity's sync is in progress
        return $this->isEntitySyncIsInProgress($this->syncStatus);
    }

    public function boot(
        AddressRepository $addressRepository,
        PhoneRepository $phoneRepository
    ): void {
        parent::boot($addressRepository, $phoneRepository);

        // Protected properties must be restored on every Livewire request.
        $this->legalEntity = $this->getLegalEntity();

        // This will ensure that the 'isSync' computed property is not cached between requests
        unset($this->isSync);
    }

    public function mount(?LegalEntity $legalEntity = null): void
    {
        parent::mount();

        $this->getLegalEntityForm();

        $this->edrStatuses = dictionary()->basics()->byName('EDR_STATE')->asCodeDescription()->toArray();
        $this->edrLegalForms = dictionary()->basics()->byName('LEGAL_FORM')->asCodeDescription()->toArray();

        $this->filterKveds();

        // Get the sync status for whole Legal Entity
        $this->syncStatus = $this->getSyncStatus();
    }

    /**
     * Try to get the LegalEntity assigned for the user
     *
     * @return LegalEntity|null
     */
    protected function getLegalEntity(): ?LegalEntity
    {
        return legalEntity()?->loadMissing(['licenses', 'addresses', 'phones', 'revisions']) ?? null;
    }

    protected function syncPermission(): array
    {
        return ['sync', $this->legalEntity];
    }

    protected function setLegalEntity(): bool
    {
        $isNotNew = parent::setLegalEntity();

        if ($isNotNew) {
            $address = data_get($this->legalEntity->toArray(), 'addresses.0', []);

            $this->mergeAddress($this->convertArrayKeysToCamelCase($address));
        }

        return $isNotNew;
    }

    /**
     * Get the legal entities related to the current legal entity through the reorganization process.
     *
     * @return Collection<int, LegalEntity>
     */
    #[Computed]
    public function relatedLegalEntities(): Collection
    {
        return $this->legalEntity->legators;
    }

    /**
     * Get the label for the current legal entity's status.
     *
     * @return string The label corresponding to the legal entity's status
     */
    public function getStatusLabelProperty(): string
    {
        return States::tryFrom($this->legalEntity->status)?->label() ?? __('forms.unknown');
    }

    /**
     * Get the CSS class for the current legal entity's status.
     *
     * @return string The CSS class corresponding to the legal entity's status
     */
    public function getStatusStyleProperty(): string
    {
        return States::tryFrom($this->legalEntity->status)?->cssClass() ?? 'status-alert-default';
    }

    /**
     * Get the label for the current legal entity's EDR status.
     *
     * @return string The label corresponding to the legal entity's EDR status
     */
    public function getEdrStatusLabelProperty(): string
    {
        return EdrStates::tryFrom($this->legalEntity->edr['state'])?->label() ?? __('forms.unknown');
    }

    /**
     * Get the CSS class for the current legal entity's EDR status.
     *
     * @return string The CSS class corresponding to the legal entity's EDR status
     */
    public function getEdrStatusStyleProperty(): string
    {
        return EdrStates::tryFrom($this->legalEntity->edr['state'])?->cssClass()
            ?? 'status-alert-default';
    }

    /**
      * Retrieves the legal entity form data.
      */
    protected function getLegalEntityForm(): void
    {
        $this->setLegalEntity(); // Retrieve basic legal entity data
        $this->legalEntityForm->fillLicense($this->legalEntity); // Get the license form data
        $this->getArchiveForm(); // Get the archive form data
        $this->getOwnerLegalEntity(); // Get the owner's legal entity data
        $this->getAccreditationForm(); // Get the accreditation form data status
        $this->getBeneficiaryForm(); // Get the beneficiary form data status
        $this->getReceiverFundsCodeForm(); // Get the receiver funds code form data status

        $this->legalEntityForm->residenceAddress = $this->address;
    }

    /**
     * Retrieves and formats specific fields from the archive form.
     */
    protected function getArchiveForm(): void
    {
        // Extracting only 'date' and 'place' fields from the first element of the archive
        if (!empty($this->legalEntityForm->archive)) {
            // if the legal entity has an archive, the 'archivationShow' property is set to true
            $this->legalEntityForm->archivationShow = true;
        }
    }

    /**
     * Get the accreditation status of the legal entity
     * (if the legal entity has an accreditation, the 'accreditationShow' property is set to true)
     *
     * @return void
     */
    protected function getAccreditationForm(): void
    {
        if (!empty($this->legalEntityForm->accreditation) && $this->legalEntityForm->accreditation['category'] !== null) {
            $this->legalEntityForm->accreditationShow = true;
        }
    }

    /**
     * If the legal entity has an beneficiary, the 'beneficiaryShow' property is set to true
     */
    protected function getBeneficiaryForm(): void
    {
        if (!empty($this->legalEntityForm->beneficiary)) {
            $this->legalEntityForm->beneficiaryShow = true;
        }
    }

    /**
     * If the legal entity has an beneficiary, the 'receiverFundsCodeShow' property is set to true
     */
    protected function getReceiverFundsCodeForm(): void
    {
        if (!empty($this->legalEntityForm->receiverFundsCode)) {
            $this->legalEntityForm->receiverFundsCodeShow = true;
        }
    }

    /**
     * Retrieves and sets the owner legal entity for the current legal entity.
     *
     * @return void
     */
    protected function getOwnerLegalEntity(): void
    {
        $owner = $this->legalEntity->getOwner();

        if ($owner === null) {
            return;
        }

        $partyUsers = $owner->party->users()->get();
        $ownerData = $owner->party->toArray() ?? [];

        $ownerData['phones'] = $owner->party->phones->toArray() ?? [];
        $ownerData['documents'] = $this->prepareDocumentsData($owner->party->documents->toArray());
        $ownerData['position'] = $owner->position;
        $ownerData['employee_id'] = $owner->uuid;

        // Return or email user logined (if it has OWNER role) or first email attached to the employee with OWNER role
        $ownerData['email'] = $partyUsers
            ->where('email', Auth::user()->email)
            ->first()?->email ?? $partyUsers->first()?->email;

        // TODO: remove it when all other entity will use the same date format
        $ownerData['birthDate'] = convertToAppDateFormat($ownerData['birthDate']);

        $this->legalEntityForm->owner = array_merge($this->legalEntityForm->owner ?? [], $ownerData);
    }

    /**
     * Prepare documents data for display or processing.
     *
     * @param  array  $documents  The raw documents data to be prepared
     * @return array
     */
    private function prepareDocumentsData(array $documents): array
    {
        if (empty($documents)) {
            return [];
        }

        return $this->convertArrayKeysToCamelCase($documents);
    }

    /**
    * Filters the KVED (Classification of Types of Economic Activities) codes.
    * This method processes and filters the collection of KVED codes associated
    *
     * @return void
    */
    protected function filterKveds(): void
    {
        $mainKved = [];
        $additionalKveds = [];

        foreach ($this->legalEntity->edr['kveds'] as $kved) {
            $kvedArr = ['code' => $kved['code'], 'name' => $kved['name']];

            if (data_get($kved, 'is_primary')) {
                $mainKved = $kvedArr;
            } else {
                $additionalKveds[] = $kvedArr;
            }
        }

        $this->mainKVED = $this->convertArrayKeysToCamelCase($mainKved);
        $this->additionalKVEDs = $this->convertArrayKeysToCamelCase($additionalKveds);
    }

    /**
     * Synchronizes the legal entity data.
     *
     * @return void
     */
    public function sync(): void
    {
        if (Auth::user()->cannot('sync', $this->legalEntity)) {
            session()->flash('error', __('legal-entity.policy.deny.sync'));

            return;
        }

        if ($this->isSyncProcessing()) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        $user = Auth::user();
        $token = Session::get(config('ehealth.api.oauth.bearer_token'));

        // Try to resume previous sync if it was paused or failed
        if (
            ($this->syncStatus === JobStatus::PAUSED->value || $this->syncStatus === JobStatus::FAILED->value)
            && $this->resumeSynchronization($user, $token)
        ) {
            Session::flash('success', __('forms.success.sync_resumed_in_background'));

            $user->notify(new SyncNotification('legal_entity', 'resumed'));

            return;
        }

        // The failed batch could have been restarted by a concurrent request, so don't start a manual sync over it
        if (
            ($this->syncStatus === JobStatus::PAUSED->value || $this->syncStatus === JobStatus::FAILED->value)
            && $this->findRunningBatchesByLegalEntity(legalEntity()->id)->contains(fn (stdClass $batch): bool => $this->isFirstLoginBatch($batch))
        ) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        // Otherwise the failed run was a manual one that has no batch to resume, so it is simply started again

        $legalEntity = legalEntity();

        $legalEntity?->setEntityStatus(JobStatus::PROCESSING);

        $oldStatus = $this->legalEntity->status;
        $oldTypeId = $this->legalEntity->legal_entity_type_id;

        try {
            $response = EHealth::legalEntity()->getDetails();

            $legalEntityData = $this->normalizeDate(['data' => $response->validate()]);

            // Set accreditation and archive to null concerns on the stored data in the DB table
            $legalEntityData = $this->filterUnprovidedFields($legalEntityData, $this->legalEntityForm->toArray());

            $this->modifyLegalEntity($legalEntityData);

            $this->legalEntityForm->fromUpdate($this->legalEntity);
        } catch (EHealthResponseException $err) {
            Log::channel('e_health_errors')->error(self::class . ':syncLegalEntity', ['error' => $err->getMessage()]);

            session()->flash('error', __('errors.ehealth.messages.server_error'));

            $legalEntity?->setEntityStatus(JobStatus::FAILED);

            return;
        } catch (EHealthValidationException $err) {
            Log::channel('e_health_errors')->error(self::class . ':syncLegalEntity', ['error' => $err->getDetails()]);

            session()->flash('error', __('errors.ehealth.messages.server_error'));

            $legalEntity?->setEntityStatus(JobStatus::FAILED);

            return;
        } catch (Throwable $err) {
            Log::channel('db_errors')->error(static::class . ': [syncLegalEntity]: ', ['error' => $err->getMessage()]);

            session()->flash('error', __('legal-entity.request.sync.errors.fail'));

            $legalEntity?->setEntityStatus(JobStatus::FAILED);

            return;
        }

        $messages = [__('forms.sync_successfull')];

        if ($legalEntityData['data']['status'] !== $oldStatus || $this->legalEntity->legal_entity_type_id !== $oldTypeId) {
            Log::channel('e_health_warnings')->warning(
                static::class . ': [syncLegalEntity]: Legal Entity type changed',
                [
                    'legal_entity_uuid' => $this->legalEntity->uuid,
                    'old_status' => $oldStatus,
                    'new_status' => $legalEntityData['data']['status'],
                ]
            );

            cache()->memo()->forget('le_type:' . $this->legalEntity->id);
            cache()->memo()->forget('allowed_permissions:' . $this->legalEntity->id . ':' . Auth::getDefaultDriver());

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            Auth::user()->unsetRelation('roles')->unsetRelation('permissions');

            // Reapply this session's token scopes through the refreshed type filters without promoting inherited permissions.
            Auth::user()->syncPermissions(app(TokenStorage::class)->getTokenScopes());

            if ($legalEntityData['data']['status'] === Status::REORGANIZED->value) {
                $messages[] = __('forms.warn_reorganized');
                $messages[] = __('forms.access_read_only');
            }
        }

        if (Auth::user()->can('syncLegators', $this->legalEntity)) {
            // Check if the legal entity has legators and if it does - synchronize them as well
            try {
                $response = EHealth::legalEntity()->getLegators($legalEntity->uuid);

                $validated = $response->validate();

                Repository::legalEntity()->saveLegators($legalEntity, $validated);
            } catch (EHealthException|EHealthConnectionException $exception) {
                $exception->handle('Error connecting when getting a legators list');

                $legalEntity?->setEntityStatus(JobStatus::FAILED);

                return;
            } catch (Throwable $err) {
                Log::channel('db_errors')->error(static::class . ': [syncLegalEntity]: ', ['error' => $err->getMessage()]);

                session()->flash('error', __('legal-entity.request.sync.errors.fail'));

                $legalEntity?->setEntityStatus(JobStatus::FAILED);

                return;
            }
        }

        $legalEntity?->setEntityStatus(JobStatus::COMPLETED);

        session()->flash('success', implode(PHP_EOL, $messages));

        // Reload the full page so the layout and sidebar use the synchronized legal entity.
        $this->redirectRoute('legal-entity.details', [$this->legalEntity], navigate: false);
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
            if ($this->isFirstLoginBatch($batch)) {
                Log::info('Resuming Equipment sync batch: ' . $batch->name . ' id: ' . $batch->id);

                if ($this->restartBatch(
                    $batch,
                    $user,
                    $encryptedToken,
                    legalEntity(),
                    fn () => legalEntity()?->setEntityStatus(JobStatus::PROCESSING)
                )) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Determine whether the batch belongs to the first login chain.
     *
     * The batches of the first login chain are named after their job, but all of them have the empty sync_entity.
     *
     * @param  stdClass  $batch
     * @return bool
     */
    private function isFirstLoginBatch(stdClass $batch): bool
    {
        return str_starts_with($batch->name, self::BATCH_NAME)
            || (app(BatchRepository::class)->find($batch->id)?->options['sync_entity'] ?? null) === '';
    }

    public function render()
    {
        return view('livewire.legal-entity.legal-entity-details');
    }
}
