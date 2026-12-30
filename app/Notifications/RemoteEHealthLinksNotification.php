<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class RemoteEHealthLinksNotification extends Notification
{
    use DeliversInAppNotification;
    use Queueable;

    public function __construct(
        public string $message,
        public string $status,
        private bool $broadcast = false,
    ) {
    }

    /**
     * Stored notification. The action picks its icon in the notification list: a success shows as completed,
     * any other status as failed.
     *
     * @param  object  $notifiable
     * @return array
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'message' => $this->message,
            'status' => $this->status,
            'action' => $this->status === 'success' ? 'completed' : 'failed'
        ];
    }

    protected function supportsBroadcasting(): bool
    {
        return $this->broadcast;
    }
}
