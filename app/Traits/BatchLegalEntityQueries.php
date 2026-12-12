<?php

declare(strict_types=1);

namespace App\Traits;

use App\Core\EHealthJob;
use App\Enums\JobStatus;
use App\Jobs\CompleteSync;
use App\Jobs\ConfidantPersonSync;
use App\Jobs\ConnectionClientSync;
use App\Jobs\ContractRequestDetailsUpsert;
use App\Jobs\DeclarationDetailsSync;
use App\Jobs\DeclarationRequestDetailsSync;
use App\Jobs\EmployeeDetailsUpsert;
use App\Jobs\EmployeeRequestDetailsUpsert;
use App\Jobs\EmployeeRequestsSyncAll;
use App\Jobs\PersonAuthMethodSync;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\Connection as ConnectionModel;
use App\Models\Contracts\ContractRequest;
use App\Models\Declaration;
use App\Models\DeclarationRequest;
use App\Models\EhealthJob as EHealthJobModel;
use App\Models\EhealthLink;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Relations\AuthenticationMethod;
use App\Models\Relations\ConfidantPerson;
use App\Models\User;
use App\Repositories\Repository;
use Closure;
use Exception;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Trait for querying batches by legal_entity_id
 */
trait BatchLegalEntityQueries
{
    /**
     * Prevent concurrent starts until the first employee request batch is visible to other requests.
     * The manual sync also fetches its first page while holding this lock.
     *
     * @param  int  $legalEntityId
     * @return Lock
     */
    protected function employeeRequestSyncLock(int $legalEntityId): Lock
    {
        return Cache::lock('employee-request-sync-start:' . $legalEntityId, 120);
    }

    /**
     * Batch names shared by daily sync, manual sync and recovery for one legal entity.
     *
     * @param  int  $legalEntityId
     * @return array{daily: string, list: string, details: string}
     */
    protected function employeeRequestBatchNames(int $legalEntityId): array
    {
        return [
            'daily' => 'Full Employee Requests Sync for LE: ' . $legalEntityId,
            'list' => EmployeeRequestsSyncAll::BATCH_NAME,
            'details' => EmployeeRequestDetailsUpsert::BATCH_NAME,
        ];
    }

    /**
     * Check queued and running request batches, including the stages shared with other syncs.
     * The request list can already be marked completed while employee details are still queued.
     *
     * @param  int  $legalEntityId
     * @return bool
     */
    protected function isEmployeeRequestSyncRunning(int $legalEntityId): bool
    {
        $names = $this->employeeRequestBatchNames($legalEntityId);

        foreach ($this->findRunningBatchesByLegalEntity($legalEntityId) as $batch) {
            $name = $this->baseBatchName($batch->name);

            if (\in_array($name, $names, true)) {
                return true;
            }

            if (!\in_array($name, [EmployeeDetailsUpsert::BATCH_NAME, CompleteSync::BATCH_NAME], true)) {
                continue;
            }

            $syncEntity = Repository::laravelBatch()->getSyncEntity($batch->options);

            if (\in_array($syncEntity, [LegalEntity::ENTITY_EMPLOYEE_REQUEST, LegalEntity::ENTITY_EMPLOYEE_REQUEST_FULL], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the entity in the synchronization process right now.
     * This determines if the entity synchronization status is valid for start/continue synchronization
     * If returns true, synchronization cannot proceed; otherwise, it can be start/continue.
     * If returns true the sync entity button's got the "disabled" state.
     *
     * @param  string|null  $entityStatus  The synchronization status of the entity to check
     * @return bool Returns true if the entity sync status is valid/successful for sync, false otherwise
     */
    protected function isEntitySyncIsInProgress(?string $entityStatus = null): bool
    {
        return JobStatus::tryFrom($entityStatus ?? '')?->blocksSync() ?? !empty($entityStatus);
    }

    /**
     * Find all batches for a specific legal entity
     *
     * @param  int  $legalEntityId
     * @param  int  $limit
     * @param  string  $orderBy
     * @return Collection<stdClass>
     */
    protected function findBatchesByLegalEntity(int $legalEntityId, int $limit = 50, string $orderBy = 'desc'): Collection
    {
        return DB::table('job_batches')
            ->where('legal_entity_id', $legalEntityId)
            ->orderBy('created_at', $orderBy)
            ->limit($limit)
            ->get();
    }

    /**
     * Find failed batches by legal entity ID
     *
     * @param  int  $legalEntityId
     * @param  string  $orderBy
     * @return Collection<stdClass>
     */
    protected function findFailedBatchesByLegalEntity(int $legalEntityId, string $orderBy = 'desc'): Collection
    {
        return DB::table('job_batches')
            ->where('legal_entity_id', $legalEntityId)
            ->where('failed_jobs', '>', 0)
            ->orderBy('cancelled_at', $orderBy)
            ->get();
    }

    /**
     * Strip the prefixes added when a failed job is re-dispatched ("retry_", "FirstLoginSync_retry_").
     *
     * @param  string  $batchName
     * @return string
     */
    protected function baseBatchName(string $batchName): string
    {
        return preg_replace('/^(FirstLoginSync_)?(retry_)?/', '', $batchName);
    }

    /**
     * Retrieves a failed batch by its name.
     *
     * @param  string  $batchName  The name of the batch to retrieve
     * @return stdClass|null The failed batch object if found, null otherwise
     */
    protected function getFailedBatch(string $batchName): ?stdClass
    {
        $batches = $this->findFailedBatchesByLegalEntity(legalEntity()->id, 'ASC') ;

        if ($batches->isEmpty()) {
            return null;
        }

        $batches = $batches->filter(fn ($batch) => $batch->name === $batchName);

        return $batches->isNotEmpty() ? $batches->first() : null;
    }

    /**
     * Restart a failed batch by its batch object
     *
     * @param  stdClass  $batch  The failed batch object
     * @param  User  $user  The user context for the new batch execution
     * @param  string  $token  Encrypted authentication token for API requests
     * @param  LegalEntity|null  $legalEntity  The legal entity context for the batch (optional)
     * @param  Closure|null  $beforeDispatch  Runs in the restart transaction before the new batch is dispatched, so the
     *                                        status it sets can't overwrite a completion made by a fast worker and is
     *                                        rolled back together with the restart on a dispatch error
     * @return bool False when the batch has no pending jobs and nothing was restarted
     */
    protected function restartBatch(stdClass $batch, User $user, string $token, ?LegalEntity $legalEntity = null, ?Closure $beforeDispatch = null): bool
    {
        $legalEntity ??= legalEntity();

        // Extraction of the failed payloads, dispatch of the new batch and removal of the old one are applied all together,
        // so a dispatch error doesn't lose the jobs
        return DB::transaction(function () use ($batch, $user, $token, $legalEntity, $beforeDispatch): bool {
            // The lock prevents the same failed batch from being restarted twice concurrently
            if (!DB::table('job_batches')->where('id', $batch->id)->lockForUpdate()->exists()) {
                return false;
            }

            $pendingJobs = $this->extractPendingJobsFromBatches($batch);

            if (empty($pendingJobs)) {
                $this->reportBatchProgress('No pending jobs found', $batch);

                return false;
            }

            $beforeDispatch?->__invoke();

            $this->restartFailedBatch($user, $batch, $token, $legalEntity, $pendingJobs);

            return true;
        });
    }

    /**
     * Find running (not finished, not cancelled) batches by legal entity ID
     *
     * @param  int  $legalEntityId
     * @return Collection<stdClass>
     */
    protected function findRunningBatchesByLegalEntity(int $legalEntityId): Collection
    {
        return DB::table('job_batches')
            ->where('legal_entity_id', $legalEntityId)
            ->whereNull('finished_at')
            ->whereNull('cancelled_at')
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * Check if legal entity has any running batches
     *
     * @param  int  $legalEntityId
     * @return bool
     */
    protected function hasRunningBatchesForLegalEntity(int $legalEntityId): bool
    {
        return DB::table('job_batches')
            ->where('legal_entity_id', $legalEntityId)
            ->whereNull('finished_at')
            ->whereNull('cancelled_at')
            ->exists();
    }

    /**
     * Check whether a batch with one of the given names (retries included) is running for the legal entity.
     *
     * Never cached: it decides whether a full sync may start right after a failed batch could not be resumed,
     * e.g. because a concurrent request has just restarted it.
     *
     * @param  array<int, string>  $batchNames
     * @return bool
     */
    protected function hasRunningBatch(array $batchNames): bool
    {
        return $this->findRunningBatchesByLegalEntity(legalEntity()->id)
            ->contains(fn (stdClass $batch): bool => \in_array($this->baseBatchName($batch->name), $batchNames, true));
    }

    /**
     * Restart a failed batch by creating a new batch with pending jobs
     *
     * @param  User  $user  The user context for the new batch execution
     * @param  stdClass  $batch  The failed batch record from job_batches table
     * @param  string  $token  Encrypted authentication token for API requests
     * @param  LegalEntity  $legalEntity  The legal entity context for the batch
     * @param  array  $pendingJobs  Array of job instances to be re-dispatched
     * @return void
     * @throws Exception If batch creation or deletion fails
     */
    protected function restartFailedBatch(User $user, stdClass $batch, string $token, LegalEntity $legalEntity, array $pendingJobs): void
    {
        $batchOptions = Bus::batch($pendingJobs)
            ->name($batch->name)
            ->withOption('legal_entity_id', $legalEntity->id)
            ->withOption('token', $token) // Here token is encrypted
            ->withOption('user', $user)
            ->onQueue('sync');

        $oldOptions = Repository::laravelBatch()->find($batch->id)?->options ?? [];

        // The jobs read the list filter and the patient context from the batch options, so they must survive the restart
        foreach (['sync_entity', 'query', 'patient_uuid', 'person_id', 'preperson_id', 'has_patient_access'] as $option) {
            if (($oldOptions[$option] ?? null) !== null) {
                $batchOptions->withOption($option, $oldOptions[$option]);
            }
        }

        // A resumed first login chain continues the overall synchronization that was paused or failed with it.
        // It is set before the dispatch, otherwise a fast worker could complete it first
        if (
            ($oldOptions['sync_entity'] ?? null) === ''
            && \in_array($legalEntity->getEntityStatus(), [JobStatus::PAUSED, JobStatus::FAILED, JobStatus::PAUSED->value, JobStatus::FAILED->value], true)
        ) {
            $legalEntity->setEntityStatus(JobStatus::PROCESSING);
        }

        $newBatch = $batchOptions->dispatch();

        $this->reportBatchProgress('Dispatched new batch', $newBatch);

        // Delete the old failed batch to prevent clutter
        Repository::laravelBatch()->delete($batch->id);

        $this->reportBatchProgress('Deleted old failed batch', $batch);
    }

    /**
     * Display summary of reportBatchProgress
     *
     * @param string $stage
     * @param object $batch
     * @return void
     */
    protected function reportBatchProgress(string $stage, object $batch): void
    {
        // This trait also runs in Livewire with a legal entity bound to the request.
        if (!legalEntity()) {
            logger()->debug($stage, ['batch_name' => $batch->name, 'batch_id' => $batch->id]);

            // Batch names can contain identifiers, so only print the stage.
            if (app()->runningConsoleCommand('queue:work', 'queue:listen')) {
                echo '[sync] ' . $stage . PHP_EOL;
            }
        }
    }

    /**
     * Extract pending jobs from failed batch by recreating job instances from failed_jobs table
     *
     * @param  stdClass  $batch  The batch record from job_batches table
     * @return array Array of unserialized job instances ready for re-dispatch
     */
    protected function extractPendingJobsFromBatches(stdClass $batch): array
    {
        $pendingJobs = [];

        $failedJobsIds = json_decode($batch->failed_job_ids, true) ?? [];

        if (empty($failedJobsIds)) {
            return [];
        }

        $jobs = DB::table('failed_jobs')
            ->whereIn('uuid', $failedJobsIds)
            ->get();

        foreach ($jobs as $job) {
            if (!isset($job->payload)) {
                continue;
            }

            $payload = json_decode($job->payload, true);

            if (isset($payload['data']['command'])) {
                $pendingJobs[] = unserialize($payload['data']['command']);
            }

            // Remove the job from failed_jobs table to prevent reprocessing
            DB::table('failed_jobs')->where('id', $job->id)->delete();
        }

        return $pendingJobs;
    }

    /**
     * Creates a chain of EmployeeDetailsUpsert jobs for all employees with PARTIAL or no sync status.
     * A position created from an applied employee request has no sync status until Get Employee details is stored.
     *
     * Jobs are created in reverse order, each next job receives the previous one as nextEntity.
     * Returns the first job in the chain, or the supplied nextEntity when no matching employees exist.
     * Returns null only when no matching employees exist and nextEntity is null.
     * So the jobs will be executed in the original order one by one.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EHealthJob|null  $nextEntity  The job to be executed after the chain completes (or null)
     * @return EHealthJob|null The first detail job, or the supplied $nextEntity when no matching employees exist.
     */
    protected function getEmployeeDetailsStartJob(LegalEntity $legalEntity, ?EHealthJob $nextEntity): ?EHealthJob
    {
        $job = null;

        // The incoming $nextEntity will be executed after the whole chain
        $previousJob = $nextEntity;

        $models = Employee::with('party')
            ->filterByLegalEntityId($legalEntity->id)
            ->where(static fn (Builder $query) => $query->filterBySyncStatus(JobStatus::PARTIAL)->orWhereNull('sync_status'))
            ->get();

        foreach ($models->reverse() as $index => $model) {
            $job = new EmployeeDetailsUpsert(
                employee: $model,
                legalEntity: $legalEntity,
                nextEntity: $previousJob
            );

            $previousJob = $job;
        }

        // Here $job is the first job in the chain (or null if no employees)
        return $job ?? $previousJob;
    }

    /**
     * After the final request list page, load pending employees before requests that may reference them.
     * The last detail job reconciles account links and roles. Without details the caller owns that step.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EHealthJob|null  $nextEntity
     * @param  bool  $canReadEmployeeDetails
     * @return EHealthJob|null
     */
    protected function getEmployeeRequestSyncDetailsJob(
        LegalEntity $legalEntity,
        ?EHealthJob $nextEntity,
        bool $canReadEmployeeDetails
    ): ?EHealthJob {
        $nextJob = $this->getEmployeeRequestDetailsStartJob($legalEntity, $nextEntity);

        return $canReadEmployeeDetails ? $this->getEmployeeDetailsStartJob($legalEntity, $nextJob) : $nextJob;
    }

    /**
     * Creates a chain of EmployeeRequestDetailsUpsert jobs for all employee_requests with PARTIAL sync status.
     *
     * Jobs are created in reverse order, each next job receives the previous one as nextEntity.
     * Returns the first job in the chain, or the supplied nextEntity when no matching employee requests exist.
     * Returns null only when no matching employee requests exist and nextEntity is null.
     * So the jobs will be executed in the original order one by one.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EHealthJob|null  $nextEntity  The job to be executed after the chain completes (or null)
     * @return EHealthJob|null The first detail job, or the supplied $nextEntity when no matching employee requests exist.
     */
    protected function getEmployeeRequestDetailsStartJob(LegalEntity $legalEntity, ?EHealthJob $nextEntity): ?EHealthJob
    {
        $job = null;

        // The incoming $nextEntity will be executed after the whole chain
        $previousJob = $nextEntity;

        $models = EmployeeRequest::filterByLegalEntityId($legalEntity->id)
            ->filterBySyncStatus(JobStatus::PARTIAL)
            ->get();

        foreach ($models->reverse() as $index => $model) {
            $job = new EmployeeRequestDetailsUpsert(
                employeeRequest: $model,
                legalEntity: $legalEntity,
                nextEntity: $previousJob
            );

            $previousJob = $job;
        }

        // Here $job is the first job in the chain (or null if no employees)
        return $job ?? $previousJob;
    }

    /**
     * Creates a chain of DeclarationDetailsSync jobs for all declarations with PARTIAL sync status.
     *
     * Jobs are created in reverse order, each next job receives the previous one as nextEntity.
     * Returns the first job in the chain (or null if there are no employees).
     * So the jobs will be executed in the original order one by one.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EHealthJob|null  $nextEntity  The job to be executed after the chain completes (or null)
     * @param  User  $user  The user initiating synchronization
     * @return EHealthJob|null The first job in the EmployeeDetailsUpsert chain, or null if there are no employees
     */
    protected function getDeclarationDataStartJob(LegalEntity $legalEntity, ?EHealthJob $nextEntity, User $user): ?EHealthJob
    {
        $job = null;

        // The incoming $nextEntity will be executed after the whole chain
        $previousJob = $nextEntity;

        $models = Declaration::with('person')
            ->filterByLegalEntityId(legalEntityId: $legalEntity->id)
            ->filterBySyncStatus(status: JobStatus::PARTIAL)
            ->forSyncBy($user, $legalEntity)
            ->get();

        foreach ($models->reverse() as $index => $model) {
            $job = new DeclarationDetailsSync(
                declaration: $model,
                legalEntity: $legalEntity,
                nextEntity: $previousJob
            );

            $previousJob = $job;
        }

        // Here $job is the first job in the chain (or null if no declarations)
        return $job ?? $previousJob;
    }

    /**
     * Creates a chain of DeclarationRequestsDetailsSync jobs for all declarationRequests with PARTIAL sync status.
     *
     * Jobs are created in reverse order, each next job receives the previous one as nextEntity.
     * Returns the first job in the chain (or null if there are no declarationRequests).
     * So the jobs will be executed in the original order one by one.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EHealthJob|null  $nextEntity  The job to be executed after the chain completes (or null)
     * @param  User  $user  The user initiating synchronization
     * @return EHealthJob|null The first job in the DeclarationRequestsDetailsSync chain, or null if there are no declarationRequests
     */
    protected function getDeclarationRequestsStartJob(LegalEntity $legalEntity, ?EHealthJob $nextEntity, User $user): ?EHealthJob
    {
        $job = null;

        // The incoming $nextEntity will be executed after the whole chain
        $nextJob = $this->getDeclarationDataStartJob($legalEntity, $nextEntity, $user);

        $models = DeclarationRequest::with(['employee', 'division', 'person'])
            ->filterByLegalEntityId(legalEntityId: $legalEntity->id)
            ->filterBySyncStatus(status: JobStatus::PARTIAL)
            ->forSyncBy($user, $legalEntity)
            ->get();

        foreach ($models->reverse() as $model) {
            $job = new DeclarationRequestDetailsSync(
                declarationRequest: $model,
                legalEntity: $legalEntity,
                nextEntity: $nextJob
            );

            $nextJob = $job;
        }

        // Here $job is the first job in the chain (or null if no declarationRequests)
        return $job ?? $nextJob;
    }

    /**
     * Creates a chain of ConfidantPersonSync jobs for all confidant_persons with PARTIAL sync status.
     *
     * Jobs are created in reverse order, each next job receives the previous one as nextEntity.
     * Returns the first job in the chain (or null if there are no confidant_persons).
     * So the jobs will be executed in the original order one by one.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EHealthJob|null  $nextEntity  The job to be executed after the chain completes (or null)
     * @return EHealthJob|null The first job in the ConfidantPersonSync chain, or null if there are no confidant_persons
     */
    protected function getConfidantPersonStartJob(LegalEntity $legalEntity, ?EHealthJob $nextEntity): ?EHealthJob
    {
        $job = null;

        // The incoming $nextEntity will be executed after the whole chain
        $previousJob = $nextEntity;

        $models = ConfidantPerson::with(['person', 'subjectPerson'])
            ->filterByLegalEntityId(legalEntityId: $legalEntity->id)
            ->filterBySyncStatus(status: JobStatus::PARTIAL)
            ->get();

        foreach ($models->reverse() as $index => $model) {
            $job = new ConfidantPersonSync(
                confidantPerson: $model,
                legalEntity: $legalEntity,
                nextEntity: $previousJob
            );

            $previousJob = $job;
        }

        // Here $job is the first job in the chain (or null if no employees)
        return $job ?? $previousJob;
    }

    /**
     * TODO: leave it for now, but we can remove it later if we don't need it anymore
     * Creates a chain of PersonAuthMethodSync jobs for all authentication methods with PARTIAL sync status.
     *
     * Jobs are created in reverse order, each next job receives the previous one as nextEntity.
     * Returns the first job in the chain (or null if there are no authentication methods).
     * So the jobs will be executed in the original order one by one.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EHealthJob|null  $nextEntity  The job to be executed after the chain completes (or null)
     * @return EHealthJob|null The first job in the PersonAuthMethodSync chain, or null if there are no authentication methods
     */
    protected function getPersonAuthMethodStartJob(LegalEntity $legalEntity, ?EHealthJob $nextEntity): ?EHealthJob
    {
        $job = null;

        // The incoming $nextEntity will be executed after the whole chain
        $previousJob = $nextEntity;

        $models = AuthenticationMethod::with('authenticatable')
            ->where('authenticatable_type', 'App\Models\Person\Person')
            ->get();

        foreach ($models->reverse() as $model) {
            $job = new PersonAuthMethodSync(
                person: $model->authenticatable,
                legalEntity: $legalEntity,
                nextEntity: $previousJob
            );

            $previousJob = $job;
        }

        // Here $job is the first job in the chain (or null if no employees)
        return $job ?? $previousJob;
    }

    /**
     * Generates a chain of jobs to fetch details for all PARTIAL contract requests.
     */
    protected function getContractRequestDetailsStartJob(LegalEntity $legalEntityModel, ?EHealthJob $nextEntityModel = null): ?EHealthJob
    {
        $partialRequestsList = ContractRequest::where('contractor_legal_entity_id', $legalEntityModel->uuid)
            ->where('sync_status', JobStatus::PARTIAL->value)
            ->get();

        if ($partialRequestsList->isEmpty()) {
            return $nextEntityModel;
        }

        // Build the chain of jobs from the bottom up
        $chainedJob = $nextEntityModel;

        foreach ($partialRequestsList as $requestModel) {
            $chainedJob = new ContractRequestDetailsUpsert(
                contractRequestModel: $requestModel,
                legalEntity: $legalEntityModel,
                nextEntity: $chainedJob
            );
        }

        return $chainedJob;
    }

    /**
     * Creates a chain of ConfidantPersonSync jobs for all confidant_persons with PARTIAL sync status.
     *
     * Jobs are created in reverse order, each next job receives the previous one as nextEntity.
     * Returns the first job in the chain (or null if there are no confidant_persons).
     * So the jobs will be executed in the original order one by one.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EHealthJob|null  $nextEntity  The job to be executed after the chain completes (or null)
     * @return EHealthJob|null The first job in the EmployeeDetailsUpsert chain, or null if there are no employees
     */
    protected function getEHealthRemoteJobsData(LegalEntity $legalEntity, ?EHealthJob $nextEntity, EHealthJobModel $eHealthJob): ?EHealthJob
    {
        $job = null;

        // The incoming $nextEntity will be executed after the whole chain
        $previousJob = $nextEntity;

        $models = EhealthLink::where('ehealth_job_id', $eHealthJob->id)
            ->where('status', JobStatus::PENDING->value)
            ->get();

        foreach ($models->reverse() as $index => $model) {
            $job = new RemoteEHealthLinksProcessing(
                eHealthLink: $model,
                legalEntity: $legalEntity,
                nextEntity: $previousJob
            );

            $previousJob = $job;
        }

        // Here $job is the first job in the chain (or null if no employees)
        return $job ?? $previousJob;
    }

    /**
     * Creates a chain of ConnectionClients jobs for all connection clients with PARTIAL sync status.
     *
     * Jobs are created in reverse order, each next job receives the previous one as nextEntity.
     * Returns the first job in the chain (or null if there are no connection clients).
     * So the jobs will be executed in the original order one by one.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EHealthJob|null  $nextEntity  The job to be executed after the chain completes (or null)
     * @return EHealthJob|null The first job in the ConnectionClients chain, or null if there are no connection clients
     */
    protected function getConnectionClientsDataJob(LegalEntity $legalEntity, ?EHealthJob $nextEntity): ?EHealthJob
    {
        $job = null;

        // The incoming $nextEntity will be executed after the whole chain
        $previousJob = $nextEntity;

        $models = ConnectionModel::where('legal_entity_id', $legalEntity->id)->get();

        foreach ($models->reverse() as $index => $model) {
            $job = new ConnectionClientSync(
                misConnection: $model,
                legalEntity: $legalEntity,
                nextEntity: $previousJob,
                isFirstLogin: $this instanceof EHealthJob && $this->isFirstLogin
            );

            $previousJob = $job;
        }

        // Here $job is the first job in the chain (or null if no employees)
        return $job ?? $previousJob;
    }
}
