<?php

namespace SupabaseLaravel\Auth\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SupabaseLaravel\Auth\Contracts\MailTemplateRenderer;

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
        if (app()->bound(MailTemplateRenderer::class)) {
            $message = app(MailTemplateRenderer::class)->message('auth.magic_link', $notifiable, [
                'action_url' => $this->url,
                'expires_in_minutes' => $this->ttlMinutes,
            ]);

            if ($message !== null) {
                return $message;
            }
        }

        return (new MailMessage)
            ->subject(__('supabase-auth::mail.magic_link_subject', ['app' => config('app.name')]))
            ->line(__('supabase-auth::mail.magic_link_intro'))
            ->action(__('supabase-auth::mail.magic_link_action'), $this->url)
            ->line(__('supabase-auth::mail.magic_link_expiry', ['minutes' => $this->ttlMinutes]));
    }
}
