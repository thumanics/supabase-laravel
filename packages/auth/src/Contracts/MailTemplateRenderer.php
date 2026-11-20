<?php

namespace SupabaseLaravel\Auth\Contracts;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * Optional hook of the host application: the e-mails of the package (magic
 * link, invitation) are drawn from its editable templates when it binds an
 * implementation. `message()` returns null (or the application does not bind
 * the contract) to keep the built-in lines.
 */
interface MailTemplateRenderer
{
    /**
     * @param  array<string, scalar|null>  $variables
     */
    public function message(string $key, object $notifiable, array $variables): ?MailMessage;
}
