<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

use RuntimeException;

/**
 * A batch the destination did not take. `retryable` false (a 4xx the
 * destination will repeat: bad payload, forbidden...) makes the runner drop
 * the batch instead of retrying it for ever; `delivered` is how many events
 * of the batch were taken before the failure (the others are retried).
 */
final class DeliveryFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = true, public readonly int $delivered = 0)
    {
        parent::__construct($message);
    }
}
