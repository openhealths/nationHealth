<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class EmployeeRequestSyncCompleted extends Notification
{
    use DeliversInAppNotification;
    use Queueable;

    public function __construct(
        public string $message,
        public string $status
    ) {
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'message' => $this->message,
            'status' => $this->status,
        ];
    }
}
