<?php

declare(strict_types=1);

namespace App\Listeners;

use Throwable;
use App\Enums\JobStatus;
use App\Events\EHealthUserLogin;
use Illuminate\Support\Facades\Log;
use App\Notifications\SyncNotification;
use App\Traits\BatchLegalEntityQueries;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;

class OnRegularLoginSyncronization implements ShouldQueue
{
    use InteractsWithQueue;
    use BatchLegalEntityQueries;

    protected const string FIRST_LOGIN_BATCH_NAME = 'FirstLoginSync';

    /**
     * This listener will be placed on the 'sync' queue
     *
     * @var string|null
     */
    public $queue = 'sync';

    /**
     * Handle the event.
     */
    public function handle(EHealthUserLogin $event): void
    {
        // Skip if this is the first login
        if ($event->isFirstLogin) {
            return;
        }

        if (app()->runningConsoleCommand('queue:work', 'queue:listen')) {
            echo '[sync] Regular login synchronization started' . PHP_EOL;
        }

        Log::debug('Checking regular login synchronization', ['legal_entity_id' => $event->legalEntity->id]);

        // Find all failed batches for this legal entity and retry them
        $failedBatches = $this->findFailedBatchesByLegalEntity($event->legalEntity->id, 'ASC');

        if ($failedBatches->isEmpty()) {
            Log::debug('No failed batches found', ['legal_entity_id' => $event->legalEntity->id]);

            return;
        }

        foreach ($failedBatches as $batch) {
            Log::debug('Found related batch', ['batch_id' => $batch->id]);

            if ($batch->name === self::FIRST_LOGIN_BATCH_NAME) {
                $event->legalEntity?->setEntityStatus(JobStatus::PROCESSING);
            }

            $this->restartBatch($batch, $event->user, $event->token, $event->legalEntity);
        }

        $event->user->notify(new SyncNotification('legal_entity', 'resumed'));
    }

    /**
     * Handle a job failure.
     *
     * @param  EHealthUserLogin  $event
     * @param  Throwable  $exception
     * @return void
     */
    public function failed(EHealthUserLogin $event, Throwable $exception): void
    {
        $errorMessage = "Regular login synchronization failed for legal entity ID: {$event->legalEntity->id}";

        // Log the error
        Log::error($errorMessage, [
            'legal_entity_id' => $event->legalEntity->id,
            'error_message' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
            'listener' => self::class,
        ]);
    }

}
