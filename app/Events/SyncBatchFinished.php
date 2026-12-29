<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Bus\Events\BatchCanceled;
use Illuminate\Bus\Events\BatchFinished;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

use function Illuminate\Support\defer;

class SyncBatchFinished implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    public function __construct(
        private readonly int $legalEntityId,
        public readonly string $batchId,
    ) {}

    public static function dispatchFor(BatchFinished|BatchCanceled $event): void
    {
        $organizationId = $event->batch->options['sync_channel'] ?? null;
        if ($organizationId === null) {
            return;
        }

        $batchId = $event->batch->id;
        if ($event instanceof BatchCanceled && $event->exception !== null) {
            // Laravel cancels the batch before failed() can save a pause or schedule a replacement.
            defer(static fn() => self::dispatch($organizationId, $batchId))->always();

            return;
        }

        self::dispatch($organizationId, $batchId);
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('sync.' . $this->legalEntityId);
    }

    public function broadcastWhen(): bool
    {
        return realtimeUpdatesEnabled();
    }
}
