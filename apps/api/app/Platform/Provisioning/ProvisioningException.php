<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use RuntimeException;

/**
 * A provisioning step that cannot be done. `reason` is a stable code
 * (ref_taken, database_exists…); the message is written here, never copied
 * from a statement that could hold a password.
 */
final class ProvisioningException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
