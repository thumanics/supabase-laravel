<?php

declare(strict_types=1);

namespace App\Services\Mail;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * An e-mail ready to leave: subject, HTML and plain-text parts.
 */
final class RenderedMail
{
    public function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text,
        public readonly string $locale,
        public readonly bool $custom,
    ) {}

    public function toMailMessage(): MailMessage
    {
        return (new MailMessage)
            ->subject($this->subject)
            ->view('emails.rendered', ['html' => $this->html, 'text' => $this->text])
            ->text('emails.rendered-text', ['html' => $this->html, 'text' => $this->text]);
    }
}
