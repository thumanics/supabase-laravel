<?php

namespace SupabaseLaravel\Auth\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MagicLinkNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $url, public readonly int $ttlMinutes) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('supabase-auth::mail.magic_link_subject', ['app' => config('app.name')]))
            ->line(__('supabase-auth::mail.magic_link_intro'))
            ->action(__('supabase-auth::mail.magic_link_action'), $this->url)
            ->line(__('supabase-auth::mail.magic_link_expiry', ['minutes' => $this->ttlMinutes]));
    }
}
