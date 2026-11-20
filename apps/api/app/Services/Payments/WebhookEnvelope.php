<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * A webhook as read, before any trust: who it is about, what it claims.
 * `lookup` keys: id, reference, provider_reference.
 */
final readonly class WebhookEnvelope
{
    /**
     * @param  array<string, string>  $lookup
     */
    public function __construct(
        public ?string $eventId,
        public array $lookup,
        public ?string $claimedState,
        public ?string $providerStatus,
        public ?string $reason = null,
        public ?int $amount = null,
        public ?string $currency = null,
        public bool $amountUnreadable = false,
    ) {}
}
