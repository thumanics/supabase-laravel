<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\Payment;

/**
 * The state a provider reports, mapped to ours. `state` is null when the
 * provider does not know the payment (nothing to conclude).
 */
final readonly class StatusResult
{
    public function __construct(
        public ?string $state,
        public ?string $providerStatus = null,
        public ?string $reason = null,
        public ?int $amount = null,
        public ?string $currency = null,
        public bool $amountUnreadable = false,
    ) {}

    public static function unknown(): self
    {
        return new self(null);
    }

    public static function pending(?string $providerStatus = null): self
    {
        return new self(Payment::PENDING, $providerStatus);
    }
}
