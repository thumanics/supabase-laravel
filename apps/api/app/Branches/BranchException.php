<?php

declare(strict_types=1);

namespace App\Branches;

use RuntimeException;

/**
 * A refusal or a failure of a branch operation: a stable code, a message
 * that holds no secret, and the HTTP status the Studio answers with.
 */
class BranchException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
