<?php

declare(strict_types=1);

namespace App\Mail;

use App\Services\Mail\MailTemplates;
use App\Services\Mail\RenderedMail;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The e-mail of an alert channel: drawn from the `ops.alert` template (Studio >
 * Modèles d'e-mails) in the application's language. Queued on the `mail` queue.
 *
 * @phpstan-import-type Message from \App\Services\Studio\Alerts\AlertNotifier
 */
class AlertMail extends Mailable
{
    use Queueable;

    private ?RenderedMail $rendered = null;

    /**
     * @param  Message  $message
     */
    public function __construct(private readonly array $message)
    {
        $this->onQueue((string) config('queue.names.mail', 'mail'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->rendered()->subject);
    }

    public function content(): Content
    {
        $mail = $this->rendered();

        return new Content(
            view: 'emails.rendered',
            text: 'emails.rendered-text',
            with: ['html' => $mail->html, 'text' => $mail->text],
        );
    }

    private function rendered(): RenderedMail
    {
        $m = $this->message;

        return $this->rendered ??= app(MailTemplates::class)->render('ops.alert', null, [
            'alert.title' => $m['title'],
            'alert.text' => $m['text'],
            'alert.severity' => strtoupper($m['kind'] === 'test' ? 'test' : $m['severity']),
            'alert.rule' => $m['rule'],
            'alert.metric' => $m['metric'],
            'alert.value' => $m['value'] === null ? '-' : (string) $m['value'],
            'alert.unit' => $m['unit'],
            'alert.at' => $m['at'],
        ]);
    }
}
