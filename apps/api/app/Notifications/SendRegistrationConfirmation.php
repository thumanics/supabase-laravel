<?php

namespace App\Notifications;

use App\Models\EmailTempDetail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class SendRegistrationConfirmation extends Notification implements ShouldQueue
{
    use Queueable;
    use RoutesToQueues;

    public $name;

    public $doc_name;

    public $compte_inscription;

    public $emailTemplate;

    /**
     * Template ID for "Registration Account Request".
     */
    private const TEMPLATE_ID = 6;

    /**
     * Create a new notification instance.
     */
    public function __construct($name, $doc_name, $compte_inscription = null, ?string $locale = null)
    {
        $this->name = $name;
        $this->doc_name = $doc_name;
        $this->compte_inscription = $compte_inscription;

        $userLocale = $locale ?? app()->getLocale();
        $this->emailTemplate = EmailTempDetail::getByTempIdAndLocale(self::TEMPLATE_ID, $userLocale);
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
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $company_name = config('app.name');
        $disk = config('filesystems.default');
        $emailTemplate = $this->emailTemplate;

        // Utiliser la locale de l'utilisateur pour les traductions
        $userLocale = $emailTemplate->locale ?? app()->getLocale();

        $subject = str_replace('{company_name}', $company_name, $emailTemplate->subject);

        $body = str_replace('{company_name}', $company_name, $emailTemplate->body);

        // Le PDF est joint s'il existe dans le storage ; il est aussi listé dans
        // le corps (le gabarit affichait "Aucun document joint." alors que le
        // PDF était bien attaché).
        $pdfContent = null;
        $files = [];
        if ($this->doc_name && Storage::disk($disk)->exists("inscriptions/{$this->doc_name}")) {
            $pdfContent = Storage::disk($disk)->get("inscriptions/{$this->doc_name}");
            $files[] = [
                'file_name' => $this->doc_name,
                'size' => round(strlen($pdfContent) / 1024, 2),
            ];
        }

        $mailMessage = (new MailMessage)
            ->subject($subject)
            ->from(config('mail.from.address'))
            ->view('emails.create', [
                'body' => $body,
                'locale' => $userLocale,
                'files' => $files,
            ]);

        if ($pdfContent !== null) {
            $mailMessage->attachData($pdfContent, $this->doc_name, [
                'mime' => 'application/pdf',
            ]);
        }

        return $mailMessage;
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            //
        ];
    }
}
