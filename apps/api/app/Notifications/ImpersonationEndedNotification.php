<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Impersonation;
use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * In-app notice sent to an account once an administrator has viewed the
 * application as that account. It does not name the administrator nor give
 * the reason (both stay in the Studio audit).
 */
class ImpersonationEndedNotification extends Notification
{
    public function __construct(public Impersonation $impersonation) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        $minutes = max(1, (int) round($this->impersonation->started_at->diffInMinutes($this->impersonation->ended_at ?? now())));

        return [
            'message' => trans('impersonation.notification', [
                'date' => $this->impersonation->started_at->locale($notifiable->getLocale())->isoFormat('L LT'),
                'minutes' => $minutes,
            ], $notifiable->getLocale()),
            'notification_type' => 'impersonation_ended',
            'model_type' => 'impersonation_ended',
        ];
    }
}
