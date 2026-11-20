<?php

namespace App\Notifications;

use App\Services\Mail\MailTemplates;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\URL;

class VerifyEmailNotification extends VerifyEmail implements ShouldQueue
{
    use Queueable;
    use RoutesToQueues;

    /**
     * Get the mail representation of the notification.
     */
    public function toMail($notifiable)
    {
        return app(MailTemplates::class)
            ->render('auth.confirm_signup', null, [
                'action_url' => $this->verificationUrl($notifiable),
                'expires_in_minutes' => (string) Config::get('auth.verification.expire', 60),
            ], $notifiable)
            ->toMailMessage();
    }

    /**
     * Get the verification URL for the given notifiable.
     */
    protected function verificationUrl($notifiable)
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            Carbon::now()->addMinutes(Config::get('auth.verification.expire', 60)),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ]
        );
    }
}
