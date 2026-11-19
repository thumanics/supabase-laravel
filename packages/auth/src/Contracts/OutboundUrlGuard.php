<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Contracts;

use RuntimeException;

/**
 * Checks an address the package is about to call (the Android SMS gateway,
 * whose URL an administrator can change from the studio) at the moment of
 * the call, and returns the HTTP client options that pin the checked
 * address (e.g. curl CURLOPT_RESOLVE), so that a DNS answer changed after
 * the check cannot send the request, and its credentials, elsewhere.
 *
 * The package binds a guard that accepts everything; the application
 * replaces it with its own rules.
 */
interface OutboundUrlGuard
{
    /**
     * @return array<string, mixed> options for the HTTP client (Guzzle request options)
     *
     * @throws RuntimeException when the address must not be called
     */
    public function options(string $url): array;
}
