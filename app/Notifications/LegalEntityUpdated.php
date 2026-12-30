<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class LegalEntityUpdated extends Notification
{
    use DeliversInAppNotification;
    use Queueable;

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'message' => __('forms.legal_entity_updated')
        ];
    }
}
