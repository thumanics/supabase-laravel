<?php

namespace App\Notifications;

use App\Services\Mail\MailTemplates;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

class ResetPasswordNotification extends ResetPassword implements ShouldQueue
{
    use Queueable;
    use RoutesToQueues;

    /**
     * Get the mail representation of the notification.
     */
    public function toMail($notifiable)
    {
        return app(MailTemplates::class)
            ->render('auth.reset_password', null, [
                'action_url' => $this->resetUrl($notifiable),
                'expires_in_minutes' => (string) config('auth.passwords.users.expire', 60),
            ], $notifiable)
            ->toMailMessage();
    }

    /**
     * Get the reset URL for the given notifiable.
     */
    protected function resetUrl($notifiable)
    {
        if (static::$createUrlCallback) {
            return call_user_func(static::$createUrlCallback, $notifiable, $this->token);
        }

        return url(route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false));
    }
}
