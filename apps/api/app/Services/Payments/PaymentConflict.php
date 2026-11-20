<?php

declare(strict_types=1);

namespace App\Services\Payments;

use RuntimeException;

/**
 * An Idempotency-Key reused with a different request (HTTP 409).
 */
class PaymentConflict extends RuntimeException {}
