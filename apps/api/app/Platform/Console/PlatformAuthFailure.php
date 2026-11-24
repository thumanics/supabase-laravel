<?php

declare(strict_types=1);

namespace App\Platform\Console;

use RuntimeException;

/**
 * A refused sign-in step of the console: `invalid_credentials`,
 * `invalid_challenge`, `invalid_code`, `account_locked`.
 */
class PlatformAuthFailure extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function status(): int
    {
        return $this->reason === 'account_locked' ? 423 : 401;
    }
}
