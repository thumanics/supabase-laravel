<?php

namespace App\Notifications;

use App\Models\User;
use App\Services\Mail\MailTemplates;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Config;

class sendEmailNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use RoutesToQueues;

    /**
     * Template key of each type of mail (see resources/mail-templates).
     */
    private const TEMPLATES = [
        'verify_email' => 'auth.confirm_signup',
        'reset_password' => 'auth.reset_password',
        'otpz' => 'auth.otp_code',
        'notification_rappel' => 'account.security_reminder',
        'account_blocked' => 'account.blocked',
        'account_unblocked' => 'account.unblocked',
        'unaccount_blocked' => 'account.unblocked',
        'account_created' => 'account.created',
    ];

    public string $type;

    public $user;

    public $verificationUrl;

    public $lang;

    public $code;

    /**
     * Create a new notification instance.
     */
    public function __construct($type, User $user, $verificationUrl, $lang, $code = null)
    {
        $this->user = $user;
        $this->lang = $lang;
        $this->code = $code;
        $this->type = $type;
        $this->verificationUrl = $verificationUrl;
        $this->locale($this->lang);
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification: the template of the
     * type, in the recipient's language (editable in Studio > Modèles d'e-mails).
     */
    public function toMail(object $notifiable): MailMessage
    {
        $key = self::TEMPLATES[$this->type] ?? 'account.notification';
        $variables = ['action_url' => (string) $this->verificationUrl];

        switch ($key) {
            case 'auth.confirm_signup':
            case 'auth.reset_password':
                $variables['expires_in_minutes'] = (string) Config::get('auth.verification.expire', 180);
                break;
            case 'auth.otp_code':
                $variables = [
                    'code' => str_replace('-', '', (string) $this->code),
                    'expires_in_minutes' => (string) config('otpz.expiration', 5),
                ];
                break;
            case 'account.created':
                $variables['temporary_password'] = (string) $this->code;
                break;
        }

        return app(MailTemplates::class)
            ->render($key, (string) $this->lang, $variables, $notifiable)
            ->toMailMessage()
            ->from((string) config('mail.from.address'));
    }
}
