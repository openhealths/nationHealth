<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\EhealthJob;
use App\Models\EhealthLink;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

class EHealthSubmissionUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    public function __construct(
        private readonly int $userId,
        public readonly int $submissionId,
    ) {}

    public static function dispatchFor(EhealthLink $submission, EhealthJob $job): void
    {
        // Neither the document author nor the user finishing the job is necessarily the submitter.
        $userId = $job->request_data['userId'] ?? null;
        if (is_int($userId)) {
            self::dispatch($userId, $submission->id);
        }
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('App.Models.User.' . $this->userId);
    }

    public function broadcastWhen(): bool
    {
        return realtimeUpdatesEnabled();
    }
}
