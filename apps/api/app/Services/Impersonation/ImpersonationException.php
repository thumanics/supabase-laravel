<?php

declare(strict_types=1);

namespace App\Services\Impersonation;

use RuntimeException;

/**
 * A refused start: the message is already translated, `status` is the HTTP
 * code and `codeName` a stable key for the front.
 */
class ImpersonationException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly string $codeName)
    {
        parent::__construct($message);
    }
}
