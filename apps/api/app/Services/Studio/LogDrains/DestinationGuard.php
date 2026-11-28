<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

/**
 * SSRF rules of the drains. A destination must be http(s); its host is
 * resolved and EVERY address is checked:
 *
 * - always refused: link-local (169.254.0.0/16, fe80::/10), cloud metadata
 *   addresses (fd00:ec2::254, 100.100.100.200, 192.0.0.192), "this network"
 *   and unspecified, multicast and reserved ranges;
 * - refused unless studio.log_drains.allow_private_networks: loopback,
 *   10/8, 172.16/12, 192.168/16, 100.64/10, ::1, fc00::/7.
 *
 * An IPv4-mapped IPv6 address is judged as its IPv4. Redirects are never
 * followed by the callers, and the validated address is pinned for the call
 * (see pinnedAddress) so that a second resolution cannot change the answer.
 */
final class DestinationGuard
{
    private const ALWAYS_REFUSED = [
        '0.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4', '240.0.0.0/4',
        '100.100.100.200/32', '192.0.0.192/32',
        '::/128', 'fe80::/10', 'ff00::/8', 'fd00:ec2::254/128',
        // Transition ranges whose embedded IPv4 is not judged above: local-use
        // NAT64, SIIT IPv4-translated, Teredo (obfuscated v4), discard and
        // documentation prefixes. No real destination lives there.
        '64:ff9b:1::/48', '::ffff:0:0:0/96', '2001::/32', '100::/64', '2001:db8::/32',
    ];

    private const PRIVATE = [
        '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10',
        '::1/128', 'fc00::/7',
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * @return array{scheme: string, host: string, port: int|null, addresses: list<string>}
     *
     * @throws UnsafeDestination
     */
    public function check(string $url): array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'], $parts['scheme']) || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new UnsafeDestination('scheme');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeDestination('credentials');
        }

        $host = trim(strtolower($parts['host']), '[]');
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolver->resolve($host);

        if ($addresses === []) {
            throw new UnsafeDestination('unresolved');
        }

        foreach ($addresses as $address) {
            $this->assertAddress($address);
        }

        return [
            'scheme' => strtolower($parts['scheme']),
            'host' => $host,
            'port' => isset($parts['port']) ? (int) $parts['port'] : null,
            'addresses' => $addresses,
        ];
    }

    /**
     * @throws UnsafeDestination
     */
    public function assertAddress(string $address): void
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            throw new UnsafeDestination('unresolved');
        }

        $packed = $this->embeddedIpv4($packed);

        foreach (self::ALWAYS_REFUSED as $cidr) {
            if ($this->inRange($packed, $cidr)) {
                throw new UnsafeDestination('forbidden');
            }
        }

        if (config('studio.log_drains.allow_private_networks', false)) {
            return;
        }

        foreach (self::PRIVATE as $cidr) {
            if ($this->inRange($packed, $cidr)) {
                throw new UnsafeDestination('private');
            }
        }
    }

    /**
     * The curl option that makes the call reach the address that was checked
     * (null for an IP literal: nothing to pin).
     *
     * @param  array{scheme: string, host: string, port: int|null, addresses: list<string>}  $checked
     * @return list<string>|null
     */
    public function pinnedAddress(array $checked): ?array
    {
        if (filter_var($checked['host'], FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        $port = $checked['port'] ?? ($checked['scheme'] === 'https' ? 443 : 80);
        $address = $checked['addresses'][0];

        return [$checked['host'].':'.$port.':'.(str_contains($address, ':') ? '['.$address.']' : $address)];
    }

    /**
     * The IPv4 address carried by an IPv6 one, which is judged instead:
     * ::ffff:a.b.c.d (mapped), 64:ff9b::a.b.c.d (NAT64), 2002:aabb:ccdd::
     * (6to4) and ::a.b.c.d (IPv4-compatible; :: and ::1 stay IPv6).
     */
    private function embeddedIpv4(string $packed): string
    {
        if (strlen($packed) !== 16) {
            return $packed;
        }

        $zeros = str_repeat("\0", 10);

        if (str_starts_with($packed, $zeros."\xff\xff") || str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\0", 8))) {
            return substr($packed, 12);
        }

        if (str_starts_with($packed, "\x20\x02")) {
            return substr($packed, 2, 4);
        }

        if (str_starts_with($packed, str_repeat("\0", 12)) && $packed !== str_repeat("\0", 16) && $packed !== str_repeat("\0", 15)."\x01") {
            return substr($packed, 12);
        }

        return $packed;
    }

    private function inRange(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $base = inet_pton($network);

        if ($base === false || strlen($base) !== strlen($packed)) {
            return false;
        }

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);

        if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($base, 0, $bytes)) {
            return false;
        }

        $remainder = $bits % 8;

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($base[$bytes]) & $mask);
    }
}
