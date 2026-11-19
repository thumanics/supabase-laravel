<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Exceptions;

use RuntimeException;

/**
 * A provider refused or could not take a text message. `transient` says
 * whether trying again later can help (timeout, HTTP 429 or 5xx) or not
 * (bad credentials, refused number, not configured). The message never
 * carries a phone number or a secret.
 */
class SmsDeliveryFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, public readonly bool $transient = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function forStatus(string $provider, int $status): self
    {
        return new self("{$provider} refused the message (HTTP {$status}).", $status, $status === 429 || $status >= 500);
    }
}
