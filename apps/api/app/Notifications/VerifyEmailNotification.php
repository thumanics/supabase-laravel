<?php

namespace App\Notifications;

use App\Http\Controllers\GenerateLinkController;
use App\Services\Mail\MailTemplates;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Config;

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
     * The same link as the one sent at sign-up (route `email.verify`, bound
     * to the address and the verification nonce of the account): there is no
     * `verification.verify` route in this application.
     */
    protected function verificationUrl($notifiable)
    {
        return GenerateLinkController::emailVerificationUrl($notifiable);
    }
}
