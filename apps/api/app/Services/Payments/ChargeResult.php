<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * What a provider returned when a payment was created.
 */
final readonly class ChargeResult
{
    /**
     * @param  array<string, string>  $secrets  tokens kept encrypted (Orange pay_token, notif_token)
     */
    public function __construct(
        public ?string $providerReference,
        public ?string $redirectUrl,
        public ?string $providerStatus = null,
        public array $secrets = [],
    ) {}
}
