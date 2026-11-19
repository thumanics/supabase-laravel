<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The e-mail of an alert channel: a subject, the sentence of the alert and
 * its figures. Queued on the `mail` queue.
 *
 * @phpstan-import-type Message from \App\Services\Studio\Alerts\AlertNotifier
 */
class AlertMail extends Mailable
{
    use Queueable;

    /**
     * @param  Message  $message
     */
    public function __construct(private readonly array $message)
    {
        $this->onQueue((string) config('queue.names.mail', 'mail'));
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: '['.strtoupper($this->message['kind'] === 'test' ? 'test' : $this->message['severity']).'] '.$this->message['title']);
    }

    public function content(): Content
    {
        $m = $this->message;
        $value = $m['value'] === null ? '-' : (string) $m['value'];
        $html = '<h2>'.e($m['title']).'</h2><p>'.e($m['text']).'</p>'
            .'<p style="color:#6b6b6b;font-size:12px">'.e($m['rule']).' &middot; '.e($m['metric']).' &middot; '.e($value).' '.e($m['unit']).' &middot; '.e($m['at']).'</p>';

        return new Content(htmlString: $html);
    }
}
