<?php

declare(strict_types=1);

namespace App\Listeners\eHealth;

use Throwable;
use Illuminate\Bus\Batch;
use App\Models\LegalEntity;
use App\Events\EHealthUserLogin;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Jobs\EmployeeRequestsSyncAll;
use App\Notifications\SyncNotification;
use App\Traits\BatchLegalEntityQueries;

class EmployeeRequestActualize
{
    use BatchLegalEntityQueries;

    private const string LOG_PREFIX = '[EmployeeGlobalSync]';

    public function handle(EHealthUserLogin $event): void
    {
        // Skip if this is the first login
        if ($event->isFirstLogin) {
            return;
        }

        $user = $event->user;
        $legalEntity = $event->legalEntity;

        if (!$user->can('employee_request:read')) {
            Log::info(self::LOG_PREFIX . " User lacks permissions. Skipping.");

            return;
        }

        $cacheKey = 'employee_request_sync_ran_for_' . $legalEntity->id . '_' . now()->toDateString();

        if ($this->isEntitySyncIsInProgress($legalEntity->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST))) {
            return;
        }

        if (!Cache::add($cacheKey, true, now()->endOfDay())) {
            Log::info(self::LOG_PREFIX . " Sync already ran today. Skipping.");

            return;
        }

        try {
            Log::info(self::LOG_PREFIX . " Dispatching global sync batch.");

            $encryptedToken = $event->token;

            $batch = Bus::batch(
                [
                    new EmployeeRequestsSyncAll($legalEntity),
                ]
            )
                ->name('Full Employee Requests Sync for LE: ' . $legalEntity->id)
                ->withOption('legal_entity_id', $legalEntity->id)
                ->withOption('token', $encryptedToken)
                ->withOption('user', $user)
                ->withOption('sync_entity', LegalEntity::ENTITY_EMPLOYEE_REQUEST_FULL)
                ->catch(function (Batch $batch, Throwable $e) use ($user) {
                    Log::error(self::LOG_PREFIX . " Batch failed: " . $e->getMessage());
                    $user->notify(new SyncNotification('employee_request_full', 'failed'));
                })
                ->onQueue('sync');

            $this->dispatchSyncBatch($batch, LegalEntity::ENTITY_EMPLOYEE_REQUEST, $legalEntity);

            $user->notify(new SyncNotification('employee_request_full', 'started'));

        } catch (Throwable $e) {
            Log::error(self::LOG_PREFIX . " Failed to dispatch batch: " . $e->getMessage());
            Cache::forget($cacheKey);
        }
    }
}
