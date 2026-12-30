<?php

declare(strict_types=1);

namespace App\Core;

use App\Classes\eHealth\EHealthResponse;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Jobs\CompleteSync;
use App\Models\LegalEntity;
use App\Models\User;
use App\Notifications\SyncNotification;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\FormTrait;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ReflectionClass;
use Throwable;

abstract class EHealthJob implements ShouldQueue
{
    use Batchable;
    use BatchLegalEntityQueries;
    use FormTrait;
    use InteractsWithQueue;
    use Queueable;

    public const string BATCH_NAME = 'FirstLoginSync';

    public const string SCOPE_REQUIRED = '';

    /**
     * The type/name of entity this job is related to.
     * Used for setting the status of the legal entity's sync process.
     *
     * @const string Empty string constant representing the legal entity itself
     */
    public const string ENTITY = '';

    /** @var int Rate limit delay in seconds (50 requests per minute = 1 request every 1.2s, using 2s for safety) */
    protected const int RATE_LIMIT_DELAY = 2;

    protected const array ERR_TO_RETRY = [401, 403, 429];

    /**
     * Authentication token for EHealth API requests
     *
     * @var string
     */
    protected string $token = '';

    /**
     * The user associated with the job, if has an active session
     *
     * @var User|null
     */
    public ?User $user = null;

    /**
     * Amount of times to attempt the job if it fails.
     *
     * @var int
     */
    public int $tries = 3;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public int $timeout = 60;

    /**
     * Amount of time (in seconds) to wait before retrying the job if it fails.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [3, 10, 30];
    }

    /**
     * Get the middleware the job should pass through.
     *
     * @return array
     */
    public function middleware(): array
    {
        // Ensure the job has a user with an active session
        $this->user ??= $this->batch()->options['user'];

        return [
            ...$this->getAdditionalMiddleware(),
            new FailOnException(static fn (Throwable $e): bool => $e instanceof EHealthResponseException && $e->isCloudflareBlock()),
        ];
    }

    public function __construct(
        public ?LegalEntity $legalEntity = null,
        protected ?EHealthJob $nextEntity = null,
        protected bool $isFirstLogin = false,
        protected int $page = 1,
        public bool $standalone = false
    ) {
        $this->onQueue('sync');
    }

    /**
     * Display summary of workerProgress
     *
     * @param string $stage
     * @return void
     */
    protected function workerProgress(string $stage): void
    {
        if (app()->runningConsoleCommand('queue:work', 'queue:listen')) {
            echo '[sync] ' . static::BATCH_NAME . ': ' . $stage . PHP_EOL;
        }
    }

    public function handle(): void
    {
        // Detail jobs may omit the constructor flag, but the batch retains the first login context.
        $this->isFirstLogin = $this->isFirstLogin || ($this->batch()?->options['sync_entity'] ?? null) === '';

        $this->workerProgress($this instanceof CompleteSync ? 'Finalizing synchronization' : "Processing page {$this->page}");

        Log::debug('Processing sync job', [
            'batch' => static::BATCH_NAME,
            'batch_id' => $this->batchId,
            'user_id' => $this->user?->id,
            'legal_entity_id' => $this->legalEntity?->id,
            'page' => $this->page,
            'first_login' => $this->isFirstLogin,
        ]);

        if (static::BATCH_NAME !== CompleteSync::BATCH_NAME) {
            $this->setEntityStatus(JobStatus::PROCESSING);
        }

        $this->token = Crypt::decryptString($this->batch()->options['token'] ?? '');

        $response = $this->sendRequest($this->token);

        $this->processResponse($response);

        if (app()->runningConsoleCommand('queue:work', 'queue:listen')) {
            $paging = $response?->getPaging();

            if (isset($paging['page_number'], $paging['total_pages'])) {
                $this->workerProgress(sprintf('Response page: %d of %d', $paging['page_number'], $paging['total_pages']));
            }
        }

        // Check if there are more pages to process
        if ($response?->isNotLast()) {
            $this->workerProgress('Scheduling next page: ' . ($this->page + 1));

            $this->batch()
                ?->add(new static(legalEntity: $this->legalEntity, page: $this->page + 1, isFirstLogin: $this->isFirstLogin, nextEntity: $this->nextEntity, standalone: $this->standalone)
                    ->delay(now()->addSeconds(self::RATE_LIMIT_DELAY)));

            return;
        }

        $nextJob = $this->getNextEntityJob();

        if ($nextJob !== null) {
            $this->workerProgress('Scheduling next job: ' . $nextJob::BATCH_NAME);
            $syncEntity = $this->batch()->options['sync_entity'] ?? null;

            if (
                $syncEntity !== static::ENTITY
                && ($nextJob::BATCH_NAME === CompleteSync::BATCH_NAME || $nextJob::ENTITY !== static::ENTITY)
            ) {
                $this->setEntityStatus(JobStatus::COMPLETED);
            }

            Bus::batch([$nextJob])
                ->name($nextJob::BATCH_NAME)
                ->withOption('legal_entity_id', $this->legalEntity->id)
                ->withOption('token', Crypt::encryptString($this->token)) // Passing the same token to the next job
                ->withOption('user', $this->user) // Passing the same user to the next job
                ->withOption('sync_entity', $syncEntity)
                ->onQueue('sync')
                ->dispatch();
        }

        if (!($this instanceof CompleteSync)) {
            $this->workerProgress('Completed');
        }
    }

    /**
     * Handle job failure and keep a blocked synchronization available for resumption.
     *
     * @param  Throwable|null  $exception
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        // An exhausted job may fail before handle() or middleware(), including jobs queued before this fix.
        $this->isFirstLogin = $this->isFirstLogin || ($this->batch()?->options['sync_entity'] ?? null) === '';

        // It is need because if job is failed the middleware doesn't called
        $olduser = $this->user ?? ($this->batch()->options['user'] ?? null);
        $blocked = $exception instanceof EHealthResponseException && $exception->isCloudflareBlock();

        Log::channel('e_health_errors')->error('Sync job failed: ', [
            'EXCEPTION' => $exception::class,
            'message' => $exception->getMessage(),
            'attempts' => $this->attempts(),
            'batch_id' => $this->batch()?->id,
            'batch_name' => static::BATCH_NAME,
            'user_id' => $olduser?->id,
            ...($blocked ? $exception->responseLogContext() : []),
        ]);

        // Changing the user cannot resolve a Cloudflare block.
        if ($blocked) {
            $this->setEntityStatus(JobStatus::PAUSED);
            $this->workerProgress('Paused due to Cloudflare block');

            $olduser?->notify(new SyncNotification('legal_entity', 'paused', $exception->getMessage()));

            return;
        }

        // Set entity status based on error code
        if (!in_array($exception->getCode(), static::ERR_TO_RETRY, true)) {
            $this->setEntityStatus(JobStatus::FAILED);

            $this->workerProgress('Failed');

            $olduser?->notify(new SyncNotification('legal_entity', 'failed'));

            return;
        }

        // A revoked token (401) does not spoil the same user's new login, unlike 403 or 429 that follow the user
        $revokedToken = $exception->getCode() === 401 ? $this->getBatchToken() : null;

        // Hashes of the tokens rejected along the retry chain, so the A -> B -> A loop of rejected tokens is impossible
        $rejectedTokenHashes = $this->batch()?->options['rejected_tokens'] ?? [];

        if ($revokedToken !== null) {
            $rejectedTokenHashes[] = hash('sha256', $revokedToken);
        }

        $rejectedTokenHashes = array_values(array_unique($rejectedTokenHashes));

        $this->user = $this->getUserWithActiveSession($olduser, $revokedToken, $rejectedTokenHashes);

        $this->workerProgress($this->user ? "Retrying with new user" : "No user found for retrying");

        if ($this->user) {
            $this->token = $this->getToken();

            $reflection = new ReflectionClass(static::class);

            $args = [];

            // Use reflection to get the constructor parameters of the current job class
            // This need due to some of job's params doesn't exist in all job classes,
            // so we need to dynamically determine which parameters to pass when creating a new instance of the job for retry
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $param) {
                $name = $param->getName();

                if (property_exists($this, $name)) {
                    $args[$name] = $this->{$name};
                }
            }

            $retryJob = new static(...$args);

            $failedJobUuids = $this->batch()?->failedJobIds ?? [];
            $failedBatchId = $this->batch()?->id;

            // For first login jobs, prefix the retry batch name with "FirstLoginSync_". For others, just use "retry_"
            $retryName = ($this->isFirstLogin ? self::BATCH_NAME . '_' : '') . 'retry_' . static::BATCH_NAME;

            $this->workerProgress('Scheduling retry');

            Bus::batch([$retryJob])
                ->name(name: $retryName)
                ->withOption('legal_entity_id', $this->legalEntity->id)
                ->withOption('token', Crypt::encryptString($this->token)) // Passing the same token to the next job
                ->withOption('user', $this->user)
                ->withOption('rejected_tokens', $rejectedTokenHashes)
                ->withOption('sync_entity', $this->batch()?->options['sync_entity'] ?? null)
                ->withOption('query', $this->batch()?->options['query'] ?? null)
                ->withOption('patient_uuid', $this->batch()?->options['patient_uuid'] ?? null)
                ->withOption('person_id', $this->batch()?->options['person_id'] ?? null)
                ->withOption('preperson_id', $this->batch()?->options['preperson_id'] ?? null)
                ->withOption('has_patient_access', $this->batch()?->options['has_patient_access'] ?? false)
                ->onQueue('sync')
                ->finally(function (Batch $batch) use ($failedJobUuids) {
                    if (!empty($failedJobUuids)) {
                        // Clean up failed jobs from previous batch to avoid clutter
                        DB::table('failed_jobs')->whereIn('uuid', $failedJobUuids)->delete();

                        Log::debug('Cleaned up failed jobs', ['count' => \count($failedJobUuids)]);
                    }
                })->dispatch();

            app(BatchRepository::class)->delete($failedBatchId);
        } else {
            $this->setEntityStatus(JobStatus::PAUSED);

            $this->workerProgress('Paused');

            // Notifications should be last in the failed() method beacuse it stopped job working
            // TODO: find out why notification stopped job's working
            $olduser->notify(new SyncNotification('legal_entity', 'paused'));
        }
    }

    /**
     * Get authentication token with deferred initialization
     *
     * @return string
     */
    protected function getToken(): string
    {
        return $this->user ? $this->getSessionToken($this->user) : '';
    }

    /**
     * Get the token that the batch was dispatched with
     *
     * @return string|null
     */
    protected function getBatchToken(): ?string
    {
        $token = $this->batch()?->options['token'] ?? null;

        return \is_string($token) && $token !== '' ? Crypt::decryptString($token) : null;
    }

    /**
     * Get the token of the session currently bound to the user, if it can serve this job.
     *
     * The session must belong to the legal entity of the job, must not be expired and must carry the required scope.
     * Otherwise an empty string is returned, so a token issued for another legal entity is never used.
     *
     * @param  User  $user
     * @param  string|null  $additionalScope  Scope required by an optional dependent job.
     * @return string
     */
    protected function getSessionToken(User $user, ?string $additionalScope = null): string
    {
        $sessionId = $user->getAttribute('session_id');

        if (!$sessionId) {
            return '';
        }

        $session = DB::table('sessions')
            ->where('id', $sessionId)
            ->where('user_id', $user->id)
            ->first();

        if (!$session) {
            return '';
        }

        $payload = unserialize(base64_decode($session->payload));

        if (!\is_array($payload)) {
            return '';
        }

        $token = $payload[config('ehealth.api.oauth.bearer_token')] ?? '';
        $scopes = $payload[config('ehealth.api.oauth.token_scopes')] ?? [];

        $isValid = $token !== ''
            && ($payload['ehealth_legal_entity_uuid'] ?? null) === $this->legalEntity->uuid
            && (int)($payload['auth_token_expires_at'] ?? 0) > time()
            && ($additionalScope === null || \in_array($additionalScope, (array)$scopes, true))
            && ($this->requiredScope() === '' || \in_array($this->requiredScope(), (array)$scopes, true));

        return $isValid ? $token : '';
    }

    /**
     * Get next entity job if needed.
     *
     * @return EHealthJob|null
     */
    protected function getNextEntityJob(): ?EHealthJob
    {
        return $this->nextEntity;
    }

    /**
     * Sets the job entity synchronization status.
     *
     * @param  JobStatus  $status  The new status to be set for the job entity
     * @return void
     */
    protected function setEntityStatus(JobStatus $status): void
    {
        $entity = static::ENTITY;

        $this->legalEntity->setEntityStatus($status, $entity);

        if ($this->isFirstLogin && ($status === JobStatus::PAUSED || $status === JobStatus::FAILED)) {
            // If first login then legal entity status should be paused/failed if any of the entities failed/paused
            $this->legalEntity->setEntityStatus(status: $status);
        }
    }

    /**
     * Send a synchronization notification to the user for a specific entity and action.
     *
     * @param  string|null  $entityType  The type of entity being synchronized (e.g., 'legal_entity', 'division', etc.)
     * @param  string  $action  The action performed (e.g., 'started', 'completed', 'failed', 'paused')
     * @return void
     */
    protected function sendEntityNotification(?string $entityType, string $action): void
    {
        $this->user->notify(new SyncNotification($entityType, $action));
    }

    /**
     * Get user with active session for the legal entity
     *
     * This method performs a complex database query to find users that meet two specific criteria:
     * 1. User must not be the current user (to avoid reusing the same user), unless the current user has logged in
     *    again and his new session holds another token than the revoked one
     * 2. User must be an employee of the specified legal entity
     * 3. User must have an active session (record exists in sessions table)
     * 4. The session bound to the user must be issued for this legal entity (see getSessionToken())
     *
     * The query uses Eloquent's whereHas() and whereExists() methods for performance optimization:
     * - whereHas('employees'): Uses LEFT JOIN to check user-employee relationship through employees table
     * - whereExists(): Uses EXISTS subquery to check for session records without joining session data
     *
     * @param  User  $user
     * @param  string|null  $revokedToken  The token that eHealth has rejected as invalid
     * @param  array<int, string>  $rejectedTokenHashes  SHA-256 hashes of the tokens rejected earlier in the retry chain
     * @return User|null
     */
    protected function getUserWithActiveSession(User $user, ?string $revokedToken = null, array $rejectedTokenHashes = []): ?User
    {
        $legalEntity = $this->legalEntity;

        setPermissionsTeamId($legalEntity->id);

        // Execute complex query to find users matching three criteria
        $users = User::with('roles', 'permissions')
            // FIRST CRITERIA: Exclude current user's party from search (if it still logined but if here (error occurs), we need to find another user)
            // The exception is a revoked token: the same user is checked below by the token of his current session
            ->when($revokedToken === null, fn ($query) => $query->whereNot('users.party_id', $user->party_id ?? 0))
            // SECOND CRITERIA: User must be employee of this legal entity
            // This uses nested whereHas to check User -> Employee relationship
            // SQL equivalent: EXISTS (SELECT 1 FROM employees WHERE employees.user_id = users.id AND employees.legal_entity_id = ?)
            ->whereHas('employees', fn ($query) => $query->where('legal_entity_id', $legalEntity->id))
            // THIRD CRITERIA: User must have active session
            // This creates an EXISTS subquery to check sessions table
            // Using SELECT 1 for performance - we only need to verify existence, not retrieve data
            // SQL equivalent: EXISTS (SELECT 1 FROM sessions WHERE sessions.user_id = users.id)
            ->whereExists(
                fn ($query) => $query->select(DB::raw(1))
                    ->from('sessions')
                    // whereColumn creates correlation between main query and subquery
                    // This ensures we check sessions for the specific user from outer query
                    ->whereColumn('sessions.user_id', 'users.id')
            )
            ->get();

        // Only the users whose current session may serve this job are suitable, and never with a rejected token
        $users = $users->reject(function (User $candidate) use ($revokedToken, $rejectedTokenHashes): bool {
            $token = $this->getSessionToken($candidate);

            return $token === ''
                || $token === $revokedToken
                || \in_array(hash('sha256', $token), $rejectedTokenHashes, true);
        });

        Log::debug('Found users with active sessions', ['count' => $users->count()]);

        // $users here is a Collection of User models. Take the first user that has the required scope/permission,
        // or null when there is none
        return empty($this->requiredScope())
            ? $users->first()
            : $users->first(fn (User $user) => $user->hasPermissionTo($this->requiredScope(), 'ehealth'));
    }

    /**
     * Get the required scope for the job.
     *
     * This method returns the scope required for the job to execute API requests or perform actions.
     * Child classes should override the SCOPE_REQUIRED constant to specify their own scope.
     *
     * @return string The required scope for the job.
     */
    protected function requiredScope(): string
    {
        return static::SCOPE_REQUIRED;
    }

    /**
     * Get data from EHealth API.
     *
     * @param  string  $token
     * @return PromiseInterface|EHealthResponse|null
     */
    abstract protected function sendRequest(string $token): PromiseInterface|EHealthResponse|null;

    /**
     * Store or update data in the database.
     *
     * @param  EHealthResponse|null  $response
     * @return void
     */
    abstract protected function processResponse(?EHealthResponse $response): void;

    /**
     * Get additional middleware specific to the job implementation.
     *
     * This method must be implemented by child classes to define job-specific middleware
     * that will be executed AFTER the base EnsureUserHasActiveSession middleware.
     *
     * Common middleware examples:
     * - RateLimited('rate-limiter-name') for API rate limiting
     * - Custom validation middleware
     * - Logging middleware
     *
     * @return array Array of middleware instances
     *
     * @example
     * protected function getAdditionalMiddleware(): array
     * {
     *     return [
     *         new RateLimited('ehealth-api-calls'),
     *         new CustomLoggingMiddleware(),
     *     ];
     * }
     */
    abstract protected function getAdditionalMiddleware(): array;
}
