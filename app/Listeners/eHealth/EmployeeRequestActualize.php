<?php

declare(strict_types=1);

namespace App\Listeners\eHealth;

use Throwable;
use App\Enums\Status;
use Illuminate\Bus\Batch;
use App\Models\LegalEntity;
use App\Events\EHealthUserLogin;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Jobs\EmployeeRequestsSyncAll;
use App\Jobs\EmployeeDetailsUpsert;
use App\Traits\BatchLegalEntityQueries;
use App\Notifications\SyncNotification;

class EmployeeRequestActualize
{
    use BatchLegalEntityQueries;

    private const string LOG_PREFIX = '[EmployeeGlobalSync]';

    /**
     * Start the daily request sync only after the initial sync and any pending request batches.
     * Skip this login if a manual or daily sync is already starting for the legal entity.
     *
     * @param  EHealthUserLogin  $event
     * @return void
     */
    public function handle(EHealthUserLogin $event): void
    {
        $legalEntity = $event->legalEntity;

        // Skip if this is the first login or the initial sync still needs to run or resume.
        if (
            $event->isFirstLogin
            || $legalEntity->status === Status::NEW->value
            || $legalEntity->isSyncBlocked()
            || $legalEntity->isSyncBlocked(LegalEntity::ENTITY_EMPLOYEE_REQUEST)
        ) {
            return;
        }

        $user = $event->user;

        if (!$user->can('employee_request:read')) {
            Log::info(self::LOG_PREFIX . " User lacks permissions. Skipping.");

            return;
        }

        $this->employeeRequestSyncLock($legalEntity->id)->get(fn () => $this->startDailySync($event));
    }

    /**
     * Check pending batches and reserve the daily sync while holding the start lock.
     *
     * @param  EHealthUserLogin  $event
     * @return void
     */
    protected function startDailySync(EHealthUserLogin $event): void
    {
        $legalEntity = $event->legalEntity;

        $user = $event->user;

        $today = now();

        $cacheKey = 'employee_request_sync_ran_for_' . $legalEntity->id . '_' . $today->toDateString();

        if (Cache::has($cacheKey)) {
            Log::info(self::LOG_PREFIX . " Sync already ran today. Skipping.");

            return;
        }

        $names = $this->employeeRequestBatchNames($legalEntity->id);

        // OnRegularLoginSyncronization may still be waiting in the queue to resume a failed batch.
        $failedBatches = $this->findFailedBatchesByLegalEntity($legalEntity->id);

        if (
            $failedBatches->contains(fn ($batch) => in_array($this->baseBatchName($batch->name), $names, true))
            || $this->isEmployeeRequestSyncRunning($legalEntity->id)
            || !Cache::add($cacheKey, true, $today->endOfDay())
        ) {
            return;
        }

        try {
            Log::info(self::LOG_PREFIX . " Dispatching global sync batch.");

            $encryptedToken = $event->token;

            Bus::batch(
                [
                    new EmployeeRequestsSyncAll($legalEntity),
                ]
            )
                ->name($names['daily'])
                ->withOption('legal_entity_id', $legalEntity->id)
                ->withOption('token', $encryptedToken)
                ->withOption('user', $user)
                ->withOption('can_read_employee_details', \in_array(EmployeeDetailsUpsert::SCOPE_REQUIRED, $event->scopes, true))
                ->withOption('sync_entity', LegalEntity::ENTITY_EMPLOYEE_REQUEST_FULL)
                ->catch(function (Batch $batch, Throwable $e) use ($user) {
                    Log::error(self::LOG_PREFIX . " Batch failed: " . $e->getMessage());
                    $user->notify(new SyncNotification('employee_request_full', 'failed'));
                })
                ->onQueue('sync')
                ->dispatch();

            $user->notify(new SyncNotification('employee_request_full', 'started'));

        } catch (Throwable $e) {
            Log::error(self::LOG_PREFIX . " Failed to dispatch batch: " . $e->getMessage());
            Cache::forget($cacheKey);
        }
    }
}
