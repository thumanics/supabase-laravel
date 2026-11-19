<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Contracts;

use SupabaseLaravel\Auth\Exceptions\SmsDeliveryFailed;

/**
 * A sender that tells which id the provider gave the message, the key of
 * its delivery reports (webhooks). Null when the provider gave none.
 * `$messageId` is the id the caller would like the message to have, for
 * a provider that accepts one (the Android gateway does): the report then
 * finds the message even before the answer is stored, and sending the same
 * id twice cannot send two messages.
 */
interface TrackedSmsSender extends SmsSender
{
    /**
     * @throws SmsDeliveryFailed when the provider refuses or cannot be reached
     */
    public function sendTracked(string $phone, string $message, ?string $messageId = null): ?string;
}
