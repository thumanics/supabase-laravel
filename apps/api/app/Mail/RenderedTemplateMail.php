<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A mail that is already drawn (subject, HTML, text): the test send of
 * Studio > Modèles d'e-mails.
 */
class RenderedTemplateMail extends Mailable
{
    public function __construct(private readonly string $mailSubject, private readonly string $htmlPart, private readonly string $textPart) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.rendered', text: 'emails.rendered-text', with: ['html' => $this->htmlPart, 'text' => $this->textPart]);
    }
}
