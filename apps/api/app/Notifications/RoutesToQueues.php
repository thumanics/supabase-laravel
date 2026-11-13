<?php

namespace App\Notifications;

/**
 * Sends each channel of a queued notification to its own queue, so a burst of
 * e-mails never delays the in-app notifications (and the other way round).
 * The names come from config/queue.php `names`; Horizon's `mail` supervisor
 * listens to both.
 */
trait RoutesToQueues
{
    /**
     * @return array<string, string>
     */
    public function viaQueues(): array
    {
        $notifications = (string) config('queue.names.notifications', 'notifications');

        return [
            'mail' => (string) config('queue.names.mail', 'mail'),
            'database' => $notifications,
            'broadcast' => $notifications,
        ];
    }
}
