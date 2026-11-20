<?php

declare(strict_types=1);

namespace App\Services\Payments;

use RuntimeException;

/**
 * A provider call that did not work. `definitive`: the provider answered and
 * refused (a 4xx), so nothing was created; otherwise the outcome is unknown
 * (timeout, 5xx) and the payment stays pending for the reconciliation.
 */
class PaymentGatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $definitive = false)
    {
        parent::__construct($message);
    }
}
