<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SupabaseLaravel\Auth\Contracts\MailTemplateRenderer;

/**
 * Sent to the NEW address of an account: the link proves the person reads
 * it, and only then does the account change address.
 */
class EmailChangeNotification extends Notification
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
            $message = app(MailTemplateRenderer::class)->message('auth.email_change', $notifiable, [
                'action_url' => $this->url,
                'expires_in_minutes' => $this->ttlMinutes,
            ]);

            if ($message !== null) {
                return $message;
            }
        }

        return (new MailMessage)
            ->subject(__('supabase-auth::mail.email_change_subject', ['app' => config('app.name')]))
            ->line(__('supabase-auth::mail.email_change_intro'))
            ->action(__('supabase-auth::mail.email_change_action'), $this->url)
            ->line(__('supabase-auth::mail.email_change_expiry', ['minutes' => $this->ttlMinutes]));
    }
}
