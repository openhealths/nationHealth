<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\EHealthSubmissionUpdated;
use App\Events\EntitySyncFinished;
use App\Events\SyncBatchFinished;
use App\Models\LegalEntity;
use Illuminate\Bus\Events\BatchCanceled;
use Illuminate\Bus\Events\BatchFinished;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (!realtimeUpdatesEnabled()) {
            return;
        }

        // Keep a Reverb outage from failing the request that saved a notification or finished a sync.
        $connection = config('queue.default');
        if (config("queue.connections.{$connection}.driver") === 'sync') {
            Queue::route(BroadcastNotificationCreated::class, connection: 'database');
            Queue::route(EHealthSubmissionUpdated::class, connection: 'database');
            Queue::route(EntitySyncFinished::class, connection: 'database');
            Queue::route(SyncBatchFinished::class, connection: 'database');
        }

        LegalEntity::updated(EntitySyncFinished::dispatchFor(...));
        Event::listen([BatchFinished::class, BatchCanceled::class], SyncBatchFinished::dispatchFor(...));

        Broadcast::routes(['middleware' => ['web', 'auth:ehealth,web', 'verified']]);

        require base_path('routes/channels.php');
    }
}
