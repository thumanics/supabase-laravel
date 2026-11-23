<?php

declare(strict_types=1);

namespace App\Services\Vault;

use RuntimeException;

/**
 * A refused vault operation. `reason` is a stable code the API turns into a
 * 422/409: `invalid_name`, `empty_value`, `not_found`, `in_use`,
 * `unknown_version`, `undecryptable`.
 */
class VaultException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
