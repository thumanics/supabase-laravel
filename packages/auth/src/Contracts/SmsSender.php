<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Contracts;

/**
 * Sends a text message to a phone number (E.164: `+33612345678`). Bound from
 * config supabase-auth.sms.driver: `log` (development: the message goes to
 * the log), `twilio`, `android_gateway` (a phone of yours), or the class name of another implementation.
 */
interface SmsSender
{
    /**
     * @throws \Throwable when the provider refuses or cannot be reached
     */
    public function send(string $phone, string $message): void;
}
