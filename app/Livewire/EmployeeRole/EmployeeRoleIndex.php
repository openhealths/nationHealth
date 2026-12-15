<?php

declare(strict_types=1);

namespace App\Livewire\EmployeeRole;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeRoleDetails;
use App\Classes\eHealth\Api\Responses\Collections\EmployeeRoleGetMany;
use App\Classes\eHealth\EHealth;
use App\Dto\EmployeeRole\Model as EmployeeRoleData;
use App\Enums\EmployeeRole\Status;
use App\Enums\JobStatus;
use App\Enums\User\Role;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\EmployeeRoleSync;
use App\Models\Employee\Employee;
use App\Models\EmployeeRole;
use App\Models\HealthcareService;
use App\Models\LegalEntity;
use App\Models\User;
use App\Notifications\SyncNotification;
use App\Repositories\Repository;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\FormTrait;
use Illuminate\Bus\Batch;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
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

class EmployeeRoleIndex extends Component
{
    use BatchLegalEntityQueries;
    use FormTrait;
    use WithPagination;

    protected const string BATCH_NAME = 'EmployeeRoleSync';

    /**
     * Whether the list shows the roles found in eHealth by the filters instead of the stored ones.
     *
     * @var bool
     */
    #[Locked]
    #[Url(as: 'search', except: false)]
    public bool $isEHealthSearch = false;

    /**
     * Selected employee, sent as employee_id.
     *
     * @var string
     */
    #[Url(as: 'employee', except: '')]
    public string $filterEmployeeId = '';

    /**
     * Selected healthcare service, sent as healthcare_service_id.
     *
     * @var string
     */
    #[Url(as: 'healthcare_service', except: '')]
    public string $filterHealthcareServiceId = '';

    /**
     * Selected status, active roles by default.
     *
     * @var string|null
     */
    #[Url(as: 'status', except: Status::ACTIVE->value)]
    public ?string $filterStatus = Status::ACTIVE->value;

    /**
     * Validated filters of the active eHealth search, used for every page of its results.
     *
     * @var array
     */
    #[Locked]
    public array $appliedFilters = [];

    protected array $dictionaryNames = ['SPECIALITY_TYPE', 'PROVIDING_CONDITION'];

    /**
     * Represents the current synchronization status for the component.
     *
     * @var string
     */
    public string $syncStatus = '';

    #[Computed]
    public function isSync(): bool
    {
        return $this->isSyncProcessing();
    }

    /**
     * Get the synchronization status of the employee roles.
     *
     * @return string The current sync status
     */
    protected function getSyncStatus(): string
    {
        return legalEntity()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_ROLE) ?? '';
    }

    /**
     * Determine if a synchronization process is currently running.
     *
     * @return bool True if a sync process is actively processing, false otherwise.
     */
    protected function isSyncProcessing(): bool
    {
        // Set the sync status only for Employee Role
        $this->syncStatus = $this->getSyncStatus();

        // Require the overall synchronization to be completed
        $legalEntitySync = legalEntity()->isSyncBlocked(LegalEntity::ENTITY_EMPLOYEE_ROLE);

        // Determine if either the Employee Role's sync is in progress
        $employeeRoleSync = $this->isEntitySyncIsInProgress($this->syncStatus);

        // Return true if either sync is in progress
        return $legalEntitySync || $employeeRoleSync;
    }

    public function boot(): void
    {
        // This will ensure that the 'isSync' computed property is not cached between requests
        unset($this->isSync);
    }

    /**
     * Load the dictionaries with deactivated values too: the list only names the values of the stored records and
     * offers none of them for selection.
     *
     * @return void
     */
    public function mount(): void
    {
        $this->dictionaries = dictionary()->basics()
            ->getMultipleFormatted($this->dictionaryNames, onlyActive: false)
            ->toArray();

        $this->syncStatus = $this->getSyncStatus();

        if ($this->isEHealthSearch) {
            $this->isEHealthSearch = false;
            $this->applySearchFilters();
        }
    }

    /**
     * Employees of the current legal entity whose type can have a role, active or not (filter options).
     * Not limited to the stored roles, so a search in eHealth works before the roles are synchronized.
     *
     * @return array
     */
    #[Computed]
    public function employees(): array
    {
        return Employee::whereLegalEntityId(legalEntity()->id)
            ->whereIn('employee_type', [Role::DOCTOR, Role::SPECIALIST, Role::ASSISTANT, Role::LABORANT])
            ->whereNotNull('uuid')
            ->with([
                'party:id,first_name,last_name,second_name',
                'specialities:specialityable_id,specialityable_type,speciality,speciality_officio',
            ])
            ->get(['id', 'uuid', 'party_id'])
            ->map(function (Employee $employee): array {
                $officioSpeciality = $employee->specialities->firstWhere('specialityOfficio', true)?->speciality;
                $specialitySuffix = $officioSpeciality
                    ? ' - ' . ($this->dictionaries['SPECIALITY_TYPE'][$officioSpeciality] ?? $officioSpeciality)
                    : '';

                return [
                    'uuid' => $employee->uuid,
                    'label' => $employee->fullName . $specialitySuffix,
                ];
            })
            ->toArray();
    }

    /**
     * Healthcare services of the current legal entity an employee role can belong to (filter options).
     * Not limited to the stored roles, so a search in eHealth works before the roles are synchronized.
     * The label names the providing condition too, since one division can have services of the same speciality with
     * different conditions.
     *
     * @return array
     */
    #[Computed]
    public function healthcareServices(): array
    {
        return Repository::healthcareService()
            ->forEmployeeRoles(legalEntity())
            ->map(fn(HealthcareService $healthcareService): array => [
                'uuid' => $healthcareService->uuid,
                'label' => $this->dictionaries['SPECIALITY_TYPE'][$healthcareService->specialityType]
                    . ' - ' . $healthcareService->division->name
                    . ($healthcareService->providingCondition
                        ? ' - ' . $this->dictionaries['PROVIDING_CONDITION'][$healthcareService->providingCondition]
                        : ''),
            ])
            ->toArray();
    }

    /**
     * Stored records of the roles found in eHealth, by uuid: the row actions work on them.
     *
     * @return Collection
     */
    #[Computed]
    public function localEmployeeRoles(): Collection
    {
        return EmployeeRole::forLegalEntity()
            ->whereIn('uuid', $this->employeeRoles->pluck('uuid'))
            ->get()
            ->keyBy('uuid');
    }

    /**
     * Employees of the roles found in eHealth, by uuid.
     *
     * @return Collection
     */
    #[Computed]
    public function employeesByUuid(): Collection
    {
        return Employee::whereLegalEntityId(legalEntity()->id)
            ->whereIn('uuid', $this->employeeRoles->pluck('employeeUuid')->unique())
            ->with('party:id,first_name,last_name,second_name')
            ->get(['id', 'uuid', 'party_id'])
            ->keyBy('uuid');
    }

    /**
     * Healthcare services of the roles found in eHealth, by uuid.
     *
     * @return Collection
     */
    #[Computed]
    public function healthcareServicesByUuid(): Collection
    {
        return HealthcareService::whereLegalEntityId(legalEntity()->id)
            ->whereIn('uuid', $this->employeeRoles->pluck('healthcareServiceUuid')->unique())
            ->with('division:id,name')
            ->get(['id', 'uuid', 'division_id', 'speciality_type', 'providing_condition'])
            ->keyBy('uuid');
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
     * Clear all filters and return to the first page of the stored roles.
     *
     * @return void
     */
    public function resetFilters(): void
    {
        $this->reset(['filterEmployeeId', 'filterHealthcareServiceId', 'filterStatus', 'isEHealthSearch', 'appliedFilters']);
        $this->resetValidation();
        $this->resetPage();
    }

    /**
     * Store a role found in eHealth that isn't stored yet, as the synchronization does.
     *
     * @param  string  $uuid
     * @param  bool  $openView  Whether to open the page of the role once it is stored
     * @return int|null Id of the stored role, null when it couldn't be stored
     */
    public function syncByUuid(string $uuid, bool $openView = false): ?int
    {
        if (Auth::user()->cannot('syncByUuid', EmployeeRole::class)) {
            Session::flash('error', __('employee-roles.policy.sync'));

            return null;
        }

        try {
            $response = EHealth::employeeRole()->getById($uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle("Error when getting $uuid employee role");

            return null;
        }

        try {
            Repository::employeeRole()->sync(new EmployeeRoleGetMany([$response->validate()]));
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                "Failed to store $uuid employee role found in eHealth",
                __('employee-roles.errors.sync_failed'),
            );

            return null;
        }

        $employeeRole = EmployeeRole::forLegalEntity()->whereUuid($uuid)->firstOrFail();

        if ($openView) {
            $this->redirectRoute('employee-role.view', [legalEntity(), $employeeRole->id], navigate: true);
        }

        return $employeeRole->id;
    }

    public function deactivate(EmployeeRole $employeeRole): void
    {
        $employeeRole->loadMissing('healthcareService:id,legal_entity_id');

        if (Auth::user()->cannot('deactivate', $employeeRole)) {
            Session::flash('error', __('employee-roles.policy.deactivate'));

            return;
        }

        try {
            $response = EHealth::employeeRole()->deactivate($employeeRole->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle("Error when deactivating $employeeRole->uuid employee role");

            return;
        }

        try {
            Repository::employeeRole()->update(
                $employeeRole,
                objectMapper()->map($response->validate(), EmployeeRoleData::class),
            );

            $this->dispatch('deactivate-success');
            Session::flash('success', __('employee-roles.success.deactivated'));
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, "Failed to deactivate $employeeRole->uuid employee role");

            return;
        }
    }

    public function sync(): void
    {
        if (Auth::user()->cannot('sync', EmployeeRole::class)) {
            Session::flash('error', __('employee-roles.policy.sync'));

            return;
        }

        if ($this->isSyncProcessing()) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        $user = Auth::user();
        $token = Session::get(config('ehealth.api.oauth.bearer_token'));

        if ($this->syncStatus === JobStatus::PAUSED->value || $this->syncStatus === JobStatus::FAILED->value) {
            if ($this->resumeSynchronization($user, $token)) {
                Session::flash('success', __('forms.success.sync_resumed'));

                $user->notify(new SyncNotification('employee_role', 'resumed'));

                return;
            }

            // The failed batch could have been restarted by a concurrent request, so don't start a full sync over it
            if ($this->hasRunningBatch([self::BATCH_NAME])) {
                Session::flash('error', __('forms.errors.sync_already_running'));

                return;
            }
        }

        try {
            $response = EHealth::employeeRole()->getMany();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error connecting when getting a employee role list');

            return;
        }

        try {
            Repository::employeeRole()->sync($response->validate());
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Error while synchronizing employee roles with eHealth: ',
                __('employee-roles.errors.sync_failed'),
            );

            return;
        }

        // If there are more pages, dispatch a job to handle the rest
        if ($response->isNotLast()) {
            try {
                Auth::user()->notify(new SyncNotification('employee_role', 'started'));
                $this->dispatchNextSyncJobs($user, $token);
                Session::flash('success', __('forms.success.sync_started'));
            } catch (Throwable $exception) {
                Log::error('Failed to dispatch EmployeeRole batch', ['exception' => $exception]);

                Auth::user()->notify(new SyncNotification('employee_role', 'failed'));
            }
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_EMPLOYEE_ROLE);

            Session::flash('success', __('forms.success.updated'));
        }
    }

    /**
     * Data of the roles found in eHealth by the filters after a search, otherwise the stored roles that match them.
     *
     * @return LengthAwarePaginator
     */
    #[Computed]
    public function employeeRoles(): LengthAwarePaginator
    {
        return $this->isEHealthSearch ? $this->searchEmployeeRolesFromEHealth() : $this->paginateLocalEmployeeRoles();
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
            'employee_id' => $this->filterEmployeeId,
            'healthcare_service_id' => $this->filterHealthcareServiceId,
            'status' => $this->filterStatus,
        ]);

        $this->isEHealthSearch = true;
    }

    /**
     * Rules of the employee role search filters.
     *
     * @return array
     */
    protected function filterValidationRules(): array
    {
        return [
            'filterEmployeeId' => ['nullable', 'uuid'],
            'filterHealthcareServiceId' => ['nullable', 'uuid'],
            'filterStatus' => ['nullable', 'string', Rule::in(Status::values())],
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
            'filterEmployeeId' => __('forms.employee'),
            'filterHealthcareServiceId' => __('employee-roles.healthcareServiceId'),
            'filterStatus' => __('forms.status.label'),
        ];
    }

    /**
     * Stored roles of the current legal entity that match the filters.
     *
     * @return LengthAwarePaginator
     */
    protected function paginateLocalEmployeeRoles(): LengthAwarePaginator
    {
        return EmployeeRole::forLegalEntity()
            ->filterByEmployeeId($this->filterEmployeeId)
            ->filterByHealthcareServiceId($this->filterHealthcareServiceId)
            ->filterByStatus($this->filterStatus)
            ->paginate(config('pagination.per_page'));
    }

    /**
     * Page of roles found in eHealth by the filters, as the data eHealth returned, without storing it.
     *
     * @return LengthAwarePaginator
     */
    protected function searchEmployeeRolesFromEHealth(): LengthAwarePaginator
    {
        $perPage = config('pagination.per_page');
        $page = $this->getPage();
        $employeeRoles = [];
        $total = 0;

        try {
            $response = EHealth::employeeRole()->getMany([
                ...$this->appliedFilters,
                'page' => $page,
                'page_size' => $perPage,
            ]);

            $employeeRoles = array_map(
                static fn(EmployeeRoleDetails $details): EmployeeRoleData => objectMapper()->map($details, EmployeeRoleData::class),
                $response->validate()->all(),
            );
            $total = $response->getPaging()['total_entries'];
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while searching employee roles');
        } catch (ValidationException) {
            Session::flash('error', __('employee-roles.errors.search_failed'));
        }

        return new LengthAwarePaginator(collect($employeeRoles), $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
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

        // Find all the EmployeeRoles failed batches for this legal entity and retry them
        $failedBatches = $this->findFailedBatchesByLegalEntity(legalEntity()->id, 'ASC');

        foreach ($failedBatches as $batch) {
            if ($this->baseBatchName($batch->name) === self::BATCH_NAME) {
                Log::info('Resuming Employee sync batch: ' . $batch->name . ' id: ' . $batch->id);

                if ($this->restartBatch(
                    $batch,
                    $user,
                    $encryptedToken,
                    legalEntity(),
                    fn() => legalEntity()?->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_EMPLOYEE_ROLE),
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
     * @return void
     * @throws Throwable
     */
    protected function dispatchNextSyncJobs(User $user, string $token): void
    {
        Bus::batch([new EmployeeRoleSync(legalEntity(), page: 2)])
            ->withOption('legal_entity_id', legalEntity()->id)
            ->withOption('token', Crypt::encryptString($token))
            ->withOption('user', $user)
            ->then(fn() => $user->notify(new SyncNotification('employee_role', 'completed')))
            ->catch(function (Batch $batch, Throwable $exception) use ($user) {
                Log::error('Employee Role sync batch failed.', [
                    'batch_id' => $batch->id,
                    'exception' => $exception,
                ]);

                $user->notify(new SyncNotification('employee_role', 'failed'));
            })
            ->onQueue('sync')
            ->name(self::BATCH_NAME)
            ->dispatch();

        legalEntity()->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_EMPLOYEE_ROLE);
    }

    public function render(): View
    {
        return view('livewire.employee-role.employee-role-index', ['employeeRoles' => $this->employeeRoles]);
    }
}
