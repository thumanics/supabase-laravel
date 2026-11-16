<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Support;

/**
 * Where the server may fetch a URL an administrator supplied (the issuer of
 * an OIDC provider and the endpoints its discovery document names, the
 * metadata of a SAML one). The request leaves with the network position of
 * the server: without this check a stolen admin session could aim it at the
 * cloud metadata service or any internal address.
 *
 * Same rules as SupabaseLaravel\Webhooks\Support\UrlPolicy, which this
 * package cannot depend on: https only; no credentials, no fragment; the
 * host is neither a loopback, link-local, private, CGNAT, multicast or
 * reserved address, nor `localhost` / `*.local` / `*.internal`..., nor a
 * numeric shorthand (`127.1`, `0x7f.0.0.1`); with `resolve_dns`, every
 * A/AAAA answer passes the same check and no answer is a refusal. The check
 * runs when the provider is saved and again before each fetch; redirects
 * are never followed. `supabase-auth.sso.url.allow_private` turns the
 * address rules off (a provider inside the network, development).
 */
class UrlGuard
{
    private const SUFFIXES = ['.localhost', '.local', '.internal', '.home.arpa', '.lan'];

    /**
     * The addresses each host resolved to when it was last accepted.
     *
     * @var array<string, list<string>>
     */
    private array $vetted = [];

    /**
     * The reason the URL is refused, or null when it may be fetched.
     */
    public function reject(string $url, ?bool $resolve = null): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return 'The URL must be absolute, with a scheme and a host.';
        }

        if (strtolower($parts['scheme']) !== 'https') {
            return 'The URL must use https.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The URL must not carry credentials.';
        }

        if (isset($parts['fragment'])) {
            return 'The URL must not carry a fragment.';
        }

        if ((bool) config('supabase-auth.sso.url.allow_private', false)) {
            return null;
        }

        // `localhost.` is `localhost`: the final dot of a fully qualified name
        // must not get a host past the checks below.
        $host = rtrim(strtolower(trim($parts['host'], '[]')), '.');

        if (($reason = $this->rejectHost($host)) !== null) {
            return $reason;
        }

        if ($resolve ?? (bool) config('supabase-auth.sso.url.resolve_dns', true)) {
            $addresses = $this->resolve($host);

            if ($addresses === []) {
                return 'The host does not resolve to any address.';
            }

            foreach ($addresses as $address) {
                if ($this->isPrivateAddress($address)) {
                    return "The host resolves to a private or reserved address ({$address}).";
                }
            }

            $this->vetted[$host] = $addresses;
        }

        return null;
    }

    /**
     * Without DNS: literal addresses and names that only mean something
     * inside the network.
     */
    public function rejectHost(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->isPrivateAddress($host) ? "The address {$host} is private or reserved." : null;
        }

        // Every label numeric (decimal, octal, 0x...): the shorthands
        // inet_aton() accepts and curl connects to, which FILTER_VALIDATE_IP
        // takes for a domain name.
        if (preg_match('/^(?:(?:0x[0-9a-f]*|[0-9]+)\.)*(?:0x[0-9a-f]*|[0-9]+)$/i', $host) === 1) {
            return "The address {$host} is not in canonical form (use a.b.c.d or a domain name).";
        }

        if ($host === 'localhost' || ! str_contains($host, '.')) {
            return 'The host must be a public domain name.';
        }

        foreach (self::SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return "The host must be a public domain name (not {$suffix}).";
            }
        }

        return null;
    }

    public function isPrivateAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($address);

            // CGNAT 100.64.0.0/10, multicast 224.0.0.0/4, broadcast.
            return $long === false
                || ($long & 0xFFC00000) === 0x64400000
                || ($long & 0xF0000000) === 0xE0000000
                || $long === 0xFFFFFFFF;
        }

        $packed = inet_pton($address);

        if ($packed === false || ord($packed[0]) === 0xFF) {
            return true;
        }

        // An IPv6 address that carries an IPv4 one is judged as the IPv4
        // address it reaches: mapped ::ffff:a.b.c.d, compatible ::a.b.c.d,
        // NAT64 64:ff9b::a.b.c.d, and 6to4 2002:AABB:CCDD::.
        $embedded = match (true) {
            substr($packed, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff",
            substr($packed, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\0\0",
            substr($packed, 0, 12) === "\0\x64\xff\x9b\0\0\0\0\0\0\0\0" => substr($packed, 12),
            substr($packed, 0, 2) === "\x20\x02" => substr($packed, 2, 4),
            default => null,
        };

        if ($embedded !== null) {
            $mapped = inet_ntop($embedded);

            return $mapped === false || $this->isPrivateAddress($mapped);
        }

        return false;
    }

    /**
     * Options of the HTTP client for a URL reject() just accepted: the
     * connection goes to the very addresses that were checked, so a name
     * that answers differently a moment later (DNS rebinding) cannot move
     * the request to an internal address.
     *
     * @return array<string, mixed>
     */
    public function pinned(string $url): array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'])) {
            return [];
        }

        $addresses = $this->vetted[rtrim(strtolower(trim($parts['host'], '[]')), '.')] ?? [];

        if ($addresses === []) {
            return [];
        }

        $list = implode(',', array_map(fn (string $address): string => str_contains($address, ':') ? "[{$address}]" : $address, $addresses));

        return ['curl' => [CURLOPT_RESOLVE => [$parts['host'].':'.($parts['port'] ?? 443).':'.$list]]];
    }

    /**
     * @return list<string>
     */
    protected function resolve(string $host): array
    {
        $addresses = [];

        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type);

            foreach ($records === false ? [] : $records as $record) {
                $address = $record['ip'] ?? $record['ipv6'] ?? null;

                if (is_string($address)) {
                    $addresses[] = $address;
                }
            }
        }

        return $addresses;
    }
}
