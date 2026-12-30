<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\BroadcastMessage;

trait DeliversInAppNotification
{
    public function via(object $notifiable): array
    {
        return $this->supportsBroadcasting() && realtimeUpdatesEnabled() ? ['database', 'broadcast'] : ['database'];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        // Laravel adds the ID and type. Only the authenticated dropdown needs the message text.
        return new BroadcastMessage([]);
    }

    protected function supportsBroadcasting(): bool
    {
        return true;
    }
}
