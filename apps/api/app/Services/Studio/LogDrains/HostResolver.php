<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

/**
 * Resolves a host name to its IPv4 and IPv6 addresses (bound in the
 * container so that tests never touch the network).
 */
interface HostResolver
{
    /**
     * @return list<string> empty when the name does not resolve
     */
    public function resolve(string $host): array;
}
