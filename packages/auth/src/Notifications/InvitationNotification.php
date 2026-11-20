<?php

namespace SupabaseLaravel\Auth\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SupabaseLaravel\Auth\Contracts\MailTemplateRenderer;

class InvitationNotification extends Notification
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
        $hours = max(1, intdiv($this->ttlMinutes, 60));

        if (app()->bound(MailTemplateRenderer::class)) {
            $message = app(MailTemplateRenderer::class)->message('auth.invite', $notifiable, [
                'action_url' => $this->url,
                'expires_in_hours' => $hours,
            ]);

            if ($message !== null) {
                return $message;
            }
        }

        return (new MailMessage)
            ->subject(__('supabase-auth::mail.invite_subject', ['app' => config('app.name')]))
            ->line(__('supabase-auth::mail.invite_intro', ['app' => config('app.name')]))
            ->action(__('supabase-auth::mail.invite_action'), $this->url)
            ->line(__('supabase-auth::mail.invite_expiry', ['hours' => $hours]));
    }
}
