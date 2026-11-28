<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the FORMER address of an account once the new one was confirmed:
 * the person who reads it learns that the account left this address, and
 * that its sessions were closed. It carries no link: nothing can be done
 * from this e-mail.
 */
class EmailChangedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $newEmail) {}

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
            ->subject(__('supabase-auth::mail.email_changed_subject', ['app' => config('app.name')]))
            ->line(__('supabase-auth::mail.email_changed_intro', ['email' => $this->newEmail]))
            ->line(__('supabase-auth::mail.email_changed_warning'));
    }
}
