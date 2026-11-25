<?php

declare(strict_types=1);

namespace App\Livewire\Declaration;

use App\Classes\eHealth\Api\Responses\Collections\DeclarationRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Dto\DeclarationRequest\Ehealth as EhealthData;
use App\Dto\DeclarationRequest\Employee as EmployeeData;
use App\Dto\DeclarationRequest\Model as DeclarationRequestData;
use App\Dto\DeclarationRequest\ModelReorganization;
use App\Dto\DeclarationRequest\Person as PersonData;
use App\Enums\Declaration\Channel;
use App\Enums\Declaration\ReorganizedStatus;
use App\Enums\Declaration\RequestStatus;
use App\Enums\Declaration\Status;
use App\Enums\JobStatus;
use App\Enums\Status as EntityStatus;
use App\Enums\User\Role;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\ConfidantPersonSync;
use App\Jobs\DeclarationRequestsSync;
use App\Jobs\DeclarationsSync;
use App\Jobs\PersonAuthMethodSync;
use App\Models\Declaration;
use App\Models\DeclarationRequest;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\User;
use App\Notifications\DeclarationSyncCompleted;
use App\Notifications\SyncNotification;
use App\Repositories\Repository;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\FormTrait;
use Exception;
use Illuminate\Bus\Batch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

class DeclarationIndex extends Component
{
    use BatchLegalEntityQueries;
    use FormTrait;
    use WithPagination;

    protected const string BATCH_NAME = 'DeclarationsSync';
    protected const string SUB_BATCH_NAME = 'DeclarationDetailsSync';
    protected const string DEPENDENT_BATCH_NAME = 'DeclarationRequestDetailsSync';

    /**
     * Search by patient first and last names.
     *
     * @var string
     */
    public string $searchByName = '';

    /**
     * Represents the current synchronization status for the component.
     *
     * @var string
     */
    public string $syncStatus = '';

    /**
     * Search by declaration and declaration request number
     *
     * @var string
     */
    public string $searchByNumber = '';

    /**
     * Default types for multiselect filter
     *
     * @var array|string[]
     */
    public array $typeFilter = ['request', 'declaration'];

    /**
     * Default status for multiselect filter
     *
     * @var array|string[]
     */
    public array $statusFilter = [Status::ACTIVE->value];

    /**
     * Channels the declaration requests have been created in.
     *
     * @var array|string[]
     */
    public array $channelFilter = [];

    public array $reorganizationFilter = [];

    /**
     * Filter for multiselect doctors
     *
     * @var array|string[]
     */
    public array $doctorFilter = [];

    /**
     * Available doctors list
     *
     * @var Collection
     */
    public Collection $doctors;

    /**
     * Count of active declarations.
     *
     * @var int
     */
    public int $countActive;

    public array $employeeIds;

    /**
     * eHealth UUIDs of the current user's doctor employees in this legal entity.
     *
     * @var array|string[]
     */
    public array $ownEmployeeUuids = [];

    public bool $isFiltersApplied = false;

    protected array $dictionaryNames = ['POSITION', 'DECLARATION_STATUSES'];

    /**
     * Determine if the declaration is synchronized.
     *
     * @return bool True if the declaration is synchronized, false otherwise.
     */
    #[Computed]
    public function isSync(): bool
    {
        return $this->isSyncProcessing();
    }

    /**
     * Get the synchronization status of the declarations
     *
     * @return string The current sync status
     */
    protected function getSyncStatus(): string
    {
        return legalEntity()->getEntityStatus(LegalEntity::ENTITY_DECLARATION) ?? '';
    }

    /**
     * Determine if a synchronization process is currently running.
     *
     * @return bool True if a sync process is actively processing, false otherwise.
     */
    protected function isSyncProcessing(): bool
    {
        // Get the sync status only for Division
        $divisionSyncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_DIVISION);

        // Get the sync status only for HealthCare Service
        $healthCareServiceSyncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_HEALTHCARE_SERVICE);

        // Get the sync status only for HealthCare Service
        $employeeSyncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE);

        // Set the sync status only for Declaration
        $this->syncStatus = $this->getSyncStatus();

        // Require the overall synchronization to be completed
        $legalEntitySync = legalEntity()->isSyncBlocked(LegalEntity::ENTITY_DECLARATION);

        // Determine if either the Division's sync is in progress
        $divisionSync = $divisionSyncStatus !== JobStatus::COMPLETED->value;

        // Determine if either the HealthCare Service's sync is in progress
        $healthCareServiceSync = $healthCareServiceSyncStatus !== JobStatus::COMPLETED->value;

        // Determine if either the Employee's sync is in progress
        $employeeSync = $employeeSyncStatus !== JobStatus::COMPLETED->value;

        // Determine if either the Declaration's sync is in progress
        $declarationSync = $this->isEntitySyncIsInProgress($this->syncStatus);

        // Return true if either sync is in progress
        return $legalEntitySync
            || $declarationSync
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

        $user = Auth::user();

        $ownEmployees = $user->party->employees()
            ->filterByLegalEntityId($legalEntity->id)
            ->active($legalEntity)
            ->get(['id', 'uuid', 'employee_type']);

        // Use only the current user's doctor employee UUIDs for the default doctor filter.
        $this->ownEmployeeUuids = $ownEmployees
            ->where('employee_type', Role::DOCTOR->value)
            ->pluck('uuid')
            ->filter()
            ->values()
            ->all();

        $this->employeeIds = $ownEmployees->pluck('id')->all();

        $this->doctors = $this->getDoctors();

        // A user with a doctor employee defaults to viewing that doctor's declarations.
        if (!empty($this->ownEmployeeUuids)) {
            $this->doctorFilter = $this->ownEmployeeUuids;
        }

        $this->countActive = Declaration::query()
            ->forEmployees($this->employeeIds)
            ->where('status', Status::ACTIVE)
            ->filterByLegalEntityId(legalEntity()->id)
            ->count();

        $this->syncStatus = $this->getSyncStatus();
    }

    public function search(): void
    {
        $this->resetPage();
        $this->isFiltersApplied = true;
    }

    public function resetFilters(): void
    {
        $this->searchByName = '';
        $this->searchByNumber = '';
        $this->typeFilter = ['request', 'declaration'];
        $this->statusFilter = [Status::ACTIVE->value];
        $this->channelFilter = [];
        $this->reorganizationFilter = [];
        $this->doctorFilter = $this->ownEmployeeUuids;

        $this->isFiltersApplied = false;

        $this->resetPage();
    }

    /**
     * Count the requests the patients have created on their own and confirmed, so they wait for the doctor signature.
     *
     * @return int
     */
    #[Computed]
    public function patientRequestsCount(): int
    {
        if (Auth::user()->hasAllowedRole([Role::OWNER, Role::REORGANIZATION_OWNER, Role::ADMIN])) {
            return 0;
        }

        return DeclarationRequest::forEmployees($this->employeeIds)
            ->filterByLegalEntityId(legalEntity()->id)
            ->whereNotNull('person_id')
            ->whereStatus(RequestStatus::APPROVED->value)
            ->whereChannel(Channel::PIS->value)
            ->count();
    }

    /**
     * Narrow the list down to the requests created by the patients.
     *
     * @return void
     */
    public function showPatientRequests(): void
    {
        $this->typeFilter = ['request'];
        $this->channelFilter = [Channel::PIS->value];
        $this->isFiltersApplied = true;

        $this->resetPage();
    }

    #[Computed]
    public function declarations(): LengthAwarePaginator
    {
        $user = Auth::user();

        $declarations = collect();
        $declarationRequests = collect();

        $searchByName = Str::squish($this->searchByName);
        $searchByNumber = trim($this->searchByNumber);
        $doctorFilter = $this->doctorFilter;

        // Pending filters must not expose another doctor's declarations before a search.
        if (!$this->isFiltersApplied && $user->hasAllowedRole(Role::DOCTOR)
            && !$user->hasAllowedRole([Role::OWNER, Role::REORGANIZATION_OWNER, Role::ADMIN])) {
            $doctorFilter = $this->ownEmployeeUuids;
        }

        $selectedEmployeeIds = $this->doctors
            ->whereIn('uuid', $doctorFilter)
            ->pluck('id')
            ->all();

        $canSearchAllDoctors = $user->hasAllowedRole(Role::DOCTOR) && $this->isFiltersApplied
            && ($searchByName !== '' || $searchByNumber !== '' || !empty($selectedEmployeeIds));

        if ($user->can('viewAny', Declaration::class)) {
            // A current doctor selection also includes their old records, matched by party, only for active declarations.
            if ($user->hasAllowedRole(Role::DOCTOR) && array_intersect($doctorFilter, $this->ownEmployeeUuids)) {
                $selectedEmployeeIds = array_values(array_unique(array_merge(
                    $selectedEmployeeIds,
                    $user->party->reorganizedEmployeeDeclarations()
                        ->hasConnectionTo(legalEntity())
                        ->whereIn('declaration_id', Declaration::where('status', Status::ACTIVE)->select('id'))
                        ->pluck('employee_id')
                        ->all(),
                )));
            }

            $employeePool = array_values(array_unique(array_merge($this->employeeIds, $selectedEmployeeIds)));

            $declarations = Declaration::with([
                'reorganizedEmployeeDeclaration',
                'declarationRequest:id,parent_declaration_uuid',
                'person:id,birth_date',
                'person.names',
            ])
                ->where(function (Builder $query) use ($user, $employeePool, $canSearchAllDoctors): void {
                    // Current-entity declarations are available in every status, subject to the user's access.
                    $query->where(fn(Builder $currentQuery) => $currentQuery->filterByLegalEntityId(legalEntity()->id)
                        ->when(
                            !$user->hasAllowedRole([Role::OWNER, Role::REORGANIZATION_OWNER, Role::ADMIN]) && !$canSearchAllDoctors,
                            fn(Builder $employeeQuery) => $employeeQuery->forEmployees($employeePool),
                        ));

                    // A matching current doctor sees only ACTIVE predecessor declarations belonging to their own party.
                    if ($user->hasAllowedRole(Role::DOCTOR) && !empty($this->ownEmployeeUuids)) {
                        $query->orWhere(fn(Builder $oldQuery) => $oldQuery->where('status', Status::ACTIVE)
                            ->whereHas('reorganizedEmployeeDeclaration', fn(Builder $reorganizationQuery) => $reorganizationQuery
                                ->hasConnectionTo(legalEntity())
                                ->where('party_id', $user->partyId)));
                    }
                })
                ->when(!empty($doctorFilter), fn(Builder $query) => $query->forEmployees($selectedEmployeeIds))
                ->get()
                ->each->setAttribute('type', 'declaration');
        }

        // Don't show declaration requests for owners and administrators
        if (!$user->hasAllowedRole([Role::OWNER, Role::REORGANIZATION_OWNER, Role::ADMIN]) && $user->can('viewAny', DeclarationRequest::class)) {
            $declarationRequests = DeclarationRequest::with([
                'person:id,birth_date',
                'person.names',
            ])
                ->forEmployees($this->employeeIds)
                ->filterByLegalEntityId(legalEntity()->id)
                // The patient of a request from the list is created and linked by its details sync
                ->whereNotNull('person_id')
                ->whereNotIn('status', [RequestStatus::SIGNED->value])
                ->get()
                ->each->setAttribute('type', 'request');
        }

        $allItems = $declarationRequests->concat($declarations);

        // Load the employees (with their party) once and share the relation across both
        // declaration and request rows so the same party is not fetched per collection.
        $employees = Employee::with('party:id,first_name,last_name,second_name')
            ->whereKey($allItems->pluck('employee_id')->unique()->filter()->all())
            ->get(['id', 'uuid', 'party_id'])
            ->keyBy('id');

        $allItems->each(
            static fn(Declaration|DeclarationRequest $item) => $item->setRelation(
                'employee',
                $employees->get($item->employee_id),
            ),
        );

        if ($this->isFiltersApplied) {
            // Filter by type
            if (!empty($this->typeFilter)) {
                $allItems = $allItems->filter(
                    fn(DeclarationRequest|Declaration $item) => \in_array($item->type, $this->typeFilter, true),
                );
            }

            // Filter by status
            if (!empty($this->statusFilter)) {
                $allItems = $allItems->filter(function (DeclarationRequest|Declaration $item) {
                    if ($item instanceof Declaration) {
                        return \in_array($item->status->value, $this->statusFilter, true);
                    }

                    return true;
                });
            }

            // Search by patient name
            if ($searchByName !== '') {
                $searchTerms = preg_split('/\s+/u', Str::lower($searchByName));

                $allItems = $allItems->filter(
                    function (DeclarationRequest|Declaration $item) use ($searchTerms) {
                        $fullName = Str::lower($item->person?->fullName ?? '');

                        foreach ($searchTerms as $searchTerm) {
                            if (!Str::contains($fullName, $searchTerm)) {
                                return false;
                            }
                        }

                        return true;
                    },
                );
            }

            // Search by declaration number
            if ($searchByNumber !== '') {
                $searchTerm = Str::lower($searchByNumber);

                $allItems = $allItems->filter(function (DeclarationRequest|Declaration $item) use ($searchTerm) {
                    $number = Str::lower($item->declaration_number ?? '');

                    return Str::contains($number, $searchTerm);
                });
            }

            // Filter by the channel the request has been created in
            if (!empty($this->channelFilter)) {
                $allItems = $allItems->filter(function (DeclarationRequest|Declaration $item) {
                    if ($item instanceof DeclarationRequest) {
                        return \in_array($item->channel, $this->channelFilter, true);
                    }

                    return true;
                });
            }

            // Filter by doctors
            if (!empty($this->doctorFilter)) {
                $allItems = $allItems->filter(function (DeclarationRequest|Declaration $item) use ($selectedEmployeeIds) {
                    return \in_array($item->employee?->id, $selectedEmployeeIds, true);
                });
            }

            // Filter by reorganization type
            if (!empty($this->reorganizationFilter)) {
                $allItems = $allItems->filter(function (DeclarationRequest|Declaration $item) {
                    if ($item instanceof DeclarationRequest) {
                        return false;
                    }

                    if ($item->status === Status::ACTIVE && $item->reorganizedEmployeeDeclaration) {
                        return \in_array(ReorganizedStatus::TO_BE_RESIGNED->value, $this->reorganizationFilter, true);
                    }

                    return $item->hasParentDeclaration()
                        && \in_array(ReorganizedStatus::RESIGNED->value, $this->reorganizationFilter, true);
                });
            }
        }

        // The newest first. A declaration is dated by the moment eHealth created it, because the local timestamp
        // only tells when the synchronisation brought it in and is the same for a whole batch of them.
        $allItems = $allItems
            ->sortByDesc(static fn(Declaration|DeclarationRequest $item): string
                => (string) ($item->insertedAt ?? $item->createdAt))
            ->values();

        // Pagination
        $perPage = config('pagination.per_page');
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $currentItems = $allItems->slice(($currentPage - 1) * $perPage, $perPage)->values();

        return new LengthAwarePaginator(
            $currentItems,
            $allItems->count(),
            $perPage,
            $currentPage,
            ['path' => request()->url()],
        );
    }

    public function sync(): void
    {
        if (Auth::user()->cannot('sync', Declaration::class)) {
            Session::flash('error', __('declarations.policy.sync'));

            return;
        }

        if ($this->isSyncProcessing()) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        $legalEntity = legalEntity();

        if (
            $legalEntity->status === EntityStatus::REORGANIZED->value
            && !$legalEntity->employees()->where('status', EntityStatus::REORGANIZED->value)->exists()
        ) {
            Session::flash('error', __('forms.errors.sync_reorg_declarations_cannot_start'));

            return;
        }

        $user = Auth::user();
        $token = Session::get(config('ehealth.api.oauth.bearer_token'));
        $user->notify(new SyncNotification('declaration', 'started'));

        // Try to resume previous sync if it was paused or failed
        if ($this->syncStatus === JobStatus::PAUSED->value || $this->syncStatus === JobStatus::FAILED->value) {
            if ($this->resumeSynchronization($user, $token)) {
                Session::flash('success', __('forms.success.sync_resumed'));

                $user->notify(new SyncNotification('declaration', 'resumed'));

                return;
            }

            // The failed batch could have been restarted by a concurrent request, so don't start a full sync over it
            if ($this->hasRunningBatch([
                self::BATCH_NAME,
                self::SUB_BATCH_NAME,
                self::DEPENDENT_BATCH_NAME,
                DeclarationRequestsSync::BATCH_NAME,
                ConfidantPersonSync::BATCH_NAME,
                PersonAuthMethodSync::BATCH_NAME,
            ])) {
                Session::flash('error', __('forms.errors.sync_already_running'));

                return;
            }
        }

        // Get declarations from eHealth filtered by legal entity
        $query = ['legal_entity_id' => $legalEntity->uuid];

        if ($user->hasAllowedRole(Role::DOCTOR) && !$user->hasAllowedRole([Role::OWNER, Role::REORGANIZATION_OWNER, Role::ADMIN])) {
            $query['employee_id'] = Employee::forParty($user->partyId)
                ->filterByLegalEntityId($legalEntity->id)
                ->doctor()
                ->active($legalEntity)
                ->firstOrFail()->uuid;
        }

        try {
            $response = EHealth::declaration()->getMany(query: $query);

            Repository::declaration()->sync(
                $legalEntity,
                collect(
                    $response->map(
                        $response->validate()->all(),
                        $legalEntity,
                    ),
                ),
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while syncing declaration requests');

            return;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while syncing declaration requests');

            return;
        }

        // Check if there are more pages to process
        if ($response->isNotLast()) {
            Bus::batch([
                new DeclarationsSync(
                    legalEntity: $legalEntity,
                    nextEntity: null,
                    page: 2,
                ),
            ])
                ->withOption('legal_entity_id', $legalEntity->id)
                ->withOption('token', Crypt::encryptString($token))
                ->withOption('user', $user)
                ->withOption('sync_entity', LegalEntity::ENTITY_DECLARATION)
                ->catch(callback: function (Batch $batch, Throwable $err) use ($user) {
                    $message = __('declarations.sync.failed');

                    Log::error('Declaration sync batch failed.', [
                        'batch_id' => $batch->id,
                        'exception' => $err,
                    ]);

                    $user->notify(new DeclarationSyncCompleted($message, 'error'));
                })
                ->onQueue('sync')
                ->name(self::BATCH_NAME)
                ->dispatch();

            legalEntity()->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_DECLARATION);

            Session::flash('success', __('declarations.sync.started'));
        } else {
            // Approved requests wait for the doctor signature, so they are synced even without declarations
            Bus::batch([new DeclarationRequestsSync(legalEntity: $legalEntity)])
                ->withOption('legal_entity_id', $legalEntity->id)
                ->withOption('token', Crypt::encryptString($token))
                ->withOption('user', $user)
                ->withOption('sync_entity', LegalEntity::ENTITY_DECLARATION)
                ->catch(callback: function (Batch $batch, Throwable $err) use ($user) {
                    $message = __('declarations.sync.failed');

                    Log::error('DeclarationRequest sync batch failed.', [
                        'batch_id' => $batch->id,
                        'exception' => $err,
                    ]);

                    $user->notify(new DeclarationSyncCompleted($message, 'error'));
                })
                ->onQueue('sync')
                ->name(DeclarationRequestsSync::BATCH_NAME)
                ->dispatch();

            legalEntity()->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_DECLARATION);

            Session::flash('success', __('declarations.sync.started'));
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

        // Find all the EmployeeRequests failed batches for this legal entity and retry them
        $failedBatches = $this->findFailedBatchesByLegalEntity(legalEntity()->id, 'ASC');

        foreach ($failedBatches as $batch) {
            $batchName = $this->baseBatchName($batch->name);

            if (
                $batchName === self::BATCH_NAME
                || $batchName === self::SUB_BATCH_NAME
                || $batchName === self::DEPENDENT_BATCH_NAME
                || $batchName === DeclarationRequestsSync::BATCH_NAME
                || $batchName === ConfidantPersonSync::BATCH_NAME
                || $batchName === PersonAuthMethodSync::BATCH_NAME
            ) {
                Log::info('Resuming Declaration sync batch: ' . $batch->name . ' id: ' . $batch->id);

                if ($this->restartBatch(
                    $batch,
                    $user,
                    $encryptedToken,
                    legalEntity(),
                    fn() => legalEntity()?->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_DECLARATION),
                )) {
                    return true;
                }
            }
        }

        return false;
    }

    public function approve(int $personId, int $declarationRequestId): void
    {
        if (!$this->ensureAbility('approve', __('declarations.policy.approve'))) {
            return;
        }

        $declarationRequest = DeclarationRequest::findOrFail($declarationRequestId);

        $this->redirectRoute(
            'declaration.edit',
            [legalEntity(), 'person' => $personId, 'declarationRequest' => $declarationRequest],
            navigate: true,
        );
    }

    public function sign(int $personId, int $declarationRequestId): void
    {
        $declarationRequest = DeclarationRequest::findOrFail($declarationRequestId);

        if (Auth::user()->cannot('sign', $declarationRequest)) {
            Session::flash('error', __('declarations.policy.sign'));

            return;
        }

        Session::flash('showSignModal');

        $this->redirectRoute(
            'declaration.edit',
            [legalEntity(), 'person' => $personId, 'declarationRequest' => $declarationRequest],
            navigate: true,
        );
    }

    /**
     * Create a new resignation declaration request for a declaration from a reorganized legal entity.
     *
     * Finds the reorganized employee declaration linked to the given declaration ID,
     * builds a new declaration request payload using the current authenticated doctor
     * and the reorganized person's data, stores it locally, sends it to eHealth,
     * updates the local record with the eHealth response, then redirects to the
     * declaration edit page to continue the approval and sign flow.
     *
     * @param  int  $declarationId  The local ID of the declaration to resign
     * @return void
     */
    public function resign(int $declarationId): void
    {
        $declaration = Declaration::findOrFail($declarationId);

        if (Auth::user()->cannot('resign', $declaration)) {
            Session::flash('error', __('declarations.policy.resign'));

            return;
        }

        $user = Auth::user();

        // Only an active declaration the current doctor holds in a legator of this legal entity can be resigned
        $reorganizedDeclaration = Declaration::whereKey($declarationId)
            ->where('status', Status::ACTIVE)
            ->first()
            ?->reorganizedEmployeeDeclaration()
            ->hasConnectionTo(legalEntity())
            ->where('party_id', $user->partyId)
            ->first();

        if (!$reorganizedDeclaration) {
            Session::flash('error', __('declarations.cannot_be_resigned'));

            return;
        }

        $currentEmployee = Employee::forUserInLegalEntity($user, legalEntity())
            ->doctor()
            ->with('division')
            ->whereHas('division')
            ->first();

        if (!$currentEmployee) {
            Session::flash('error', __('declarations.active_doctor_required'));

            return;
        }

        $reorganizedPerson = Person::find($reorganizedDeclaration->personId);

        $resignRequestData = objectMapper()->map(
            new ModelReorganization(
                authorizeWith: null,
                declarationUuid: $reorganizedDeclaration->declarationUuid,
                person: new PersonData(
                    uuid: $reorganizedPerson->uuid,
                    id: $reorganizedPerson->id,
                ),
                currentEmployee: new EmployeeData(
                    uuid: $currentEmployee->uuid,
                    divisionUuid: $currentEmployee->division->uuid,
                    id: $currentEmployee->id,
                    divisionId: $currentEmployee->division->id,
                ),
            ),
            DeclarationRequestData::class,
        );

        try {
            $payload = objectMapper()
                ->map($resignRequestData, EhealthData::class)
                ->toArray();

            $response = EHealth::declarationRequest()->create($payload);

            $responseData = $response->validate();

            try {
                $declarationRequest = DB::transaction(function () use ($resignRequestData, $responseData, $response) {
                    $declarationRequest = Repository::declarationRequest()
                        ->store($resignRequestData);

                    Repository::declarationRequest()->update(
                        $declarationRequest,
                        objectMapper()->map(
                            new DeclarationRequestDetails(
                                $response->map(
                                    $responseData->all(),
                                    $declarationRequest,
                                    legalEntity(),
                                ),
                            ),
                            DeclarationRequestData::class,
                        ),
                    );
                    Repository::declarationRequest()->cancelPendingRequests($declarationRequest->personId, $declarationRequest->id);

                    return $declarationRequest;
                });
            } catch (Exception $exception) {
                $this->handleDatabaseErrors($exception, 'Error updating declaration request after response');
                Session::flash('error', __('messages.database_error'));

                return;
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when resending create resign declaration request');

            return;
        }

        Session::flash('success', __('declarations.request_created'));

        $this->redirectRoute(
            'declaration.edit',
            [legalEntity(), 'person' => $reorganizedPerson->id, 'declarationRequest' => $declarationRequest],
            navigate: true,
        );
    }

    /**
     * Reject a declaration request that is still awaiting the patient.
     *
     * @param  DeclarationRequest  $declarationRequest
     * @return void
     */
    public function reject(DeclarationRequest $declarationRequest): void
    {
        if (Auth::user()->cannot('reject', $declarationRequest)) {
            Session::flash('error', __('declarations.policy.reject'));

            return;
        }

        try {
            $response = EHealth::declarationRequest()->reject($declarationRequest->uuid);

            Repository::declarationRequest()->updateAfterReject(
                $declarationRequest,
                objectMapper()->map(
                    $response->validate(),
                    DeclarationRequestData::class,
                ),
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while rejecting declaration request');

            return;
        } catch (Exception $exception) {
            $this->handleDatabaseErrors($exception, 'Error updating status in declaration request');

            return;
        }

        Session::flash('success', __('declarations.rejected_declaration_request'));
    }

    /**
     * Delete declaration request with status DRAFT from DB.
     *
     * @param  DeclarationRequest  $declarationRequest
     * @return void
     */
    public function delete(DeclarationRequest $declarationRequest): void
    {
        if (Auth::user()->cannot('delete', $declarationRequest)) {
            Session::flash('error', __('declarations.policy.delete'));

            return;
        }

        try {
            DeclarationRequest::destroy($declarationRequest->id);
        } catch (Exception $exception) {
            $this->handleDatabaseErrors($exception, 'Error while deleting declaration request');

            return;
        }
    }

    /**
     * Ensure that the authenticated user has the given ability; if not, flash an error message.
     *
     * @param  string  $ability
     * @param  string  $errorMessage
     * @return bool
     */
    protected function ensureAbility(string $ability, string $errorMessage): bool
    {
        if (Auth::user()->cannot($ability, DeclarationRequest::class)) {
            Session::flash('error', $errorMessage);

            return false;
        }

        return true;
    }

    /**
     * Get list of doctors in current legal entity.
     *
     * @return Collection
     */
    protected function getDoctors(): Collection
    {
        return Employee::with('party:id,last_name,first_name')
            ->doctor()
            ->filterByLegalEntityId(legalEntity()->id)
            ->where(fn(Builder $query) => $query->whereHas('declarations')
                ->orWhereIn('uuid', $this->ownEmployeeUuids))
            ->get(['id', 'uuid', 'party_id', 'position'])
            ->map(fn(Employee $doctor) => [
                'id' => $doctor->id,
                'uuid' => $doctor->uuid,
                'fullName' => trim(
                    $doctor->party->fullName . ' - '
                    . ($this->dictionaries['POSITION'][$doctor->position] ?? $doctor->position),
                ),
            ]);
    }

    public function render(): View
    {
        return view('livewire.declaration.declaration-index', ['declarations' => $this->declarations]);
    }
}
