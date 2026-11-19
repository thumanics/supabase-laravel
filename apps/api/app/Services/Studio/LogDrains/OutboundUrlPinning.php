<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

use RuntimeException;
use SupabaseLaravel\Auth\Contracts\OutboundUrlGuard;

/**
 * The rules of the log drains (DestinationGuard: no metadata / link-local
 * address, private networks per studio.log_drains.allow_private_networks,
 * no credentials in the URL) for the addresses packages/auth calls, such as
 * the Android SMS gateway: checked at the moment of the call and pinned to
 * the address that was checked.
 */
final class OutboundUrlPinning implements OutboundUrlGuard
{
    public function __construct(private readonly DestinationGuard $guard) {}

    public function options(string $url): array
    {
        try {
            $checked = $this->guard->check($url);
        } catch (UnsafeDestination $e) {
            throw new RuntimeException('Outbound address refused ('.$e->reason.').', 0, $e);
        }

        $pin = $this->guard->pinnedAddress($checked);

        return $pin !== null && defined('CURLOPT_RESOLVE') ? ['curl' => [CURLOPT_RESOLVE => $pin]] : [];
    }
}
