<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

use RuntimeException;

/**
 * A destination the server must not call (bad scheme, metadata or private
 * address, unresolvable host). `reason` is a key of the lang file studio.php
 * under `log_drain_url_*`.
 */
final class UnsafeDestination extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
