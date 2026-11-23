<?php

declare(strict_types=1);

namespace App\Services\AuthHooks;

use RuntimeException;
use Throwable;

/**
 * A hook could not be called or did not answer as agreed. `reason` is a
 * short code (timeout, unreachable, unsafe_url, http_status, invalid_response,
 * database, misconfigured...); the message is for the log and for the
 * administrator testing the hook, and never carries a secret.
 */
class HookError extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '', ?Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : $reason, 0, $previous);
    }
}
