<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Support;

use Illuminate\Contracts\Config\Repository;

/**
 * Where a webhook may point (anti-SSRF). The server makes the request
 * with its own network position: without this check an administrator (or
 * a stolen admin session) could aim it at the cloud metadata service,
 * Redis, MinIO or any internal address, and read the answer in the
 * delivery history.
 *
 * Rules (config webhooks.url): https required unless `require_https` is
 * off; no credentials in the URL; the host must not be a loopback,
 * link-local, private, CGNAT, multicast or reserved address, nor
 * `localhost` / `*.localhost` / `*.local` / `*.internal` / `*.home.arpa`,
 * nor a bare single-label name, unless `allow_private` is on; a host
 * made of numeric labels only (`127.1`, `0x7f.0.0.1`, `0177.0.0.1`: the
 * shorthands curl and the resolver accept) is an address, refused unless
 * it is the canonical dotted-quad form and public; with `resolve_dns`,
 * the host must resolve and every A/AAAA answer must pass the same
 * address check (no answer: refused, fail closed). The check runs when
 * the URL is saved and again right before each delivery, so a later DNS
 * change is caught too (a rebinding between that check and the
 * connection itself is not: isolate the worker's network when that
 * matters).
 *
 * https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html
 */
class UrlPolicy
{
    private const SUFFIXES = ['.localhost', '.local', '.internal', '.home.arpa', '.lan'];

    public function __construct(protected Repository $config) {}

    /**
     * The reason the URL is refused, or null when it may be used.
     */
    public function reject(string $url, ?bool $resolve = null): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return 'The URL must be absolute, with a scheme and a host.';
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return 'The URL must use http or https.';
        }

        if ($scheme !== 'https' && $this->requireHttps()) {
            return 'The URL must use https.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The URL must not carry credentials.';
        }

        if (isset($parts['fragment'])) {
            return 'The URL must not carry a fragment.';
        }

        $host = strtolower(trim($parts['host'], '[]'));

        if ($this->allowPrivate()) {
            return null;
        }

        if ($reason = $this->rejectHost($host)) {
            return $reason;
        }

        if ($resolve ?? $this->resolveDns()) {
            $addresses = $this->resolve($host);

            if ($addresses === []) {
                return 'The host does not resolve to any address.';
            }

            foreach ($addresses as $address) {
                if ($this->isPrivateAddress($address)) {
                    return "The host resolves to a private or reserved address ({$address}).";
                }
            }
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

        if ($this->looksLikeAddress($host)) {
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

    /**
     * Every label is decimal, octal (leading 0) or hexadecimal (0x): the
     * numeric shorthands inet_aton() accepts (`127.1`, `0x7f.0.0.1`,
     * `0177.0.0.1`, `2130706433`), which curl connects to 127.0.0.1 while
     * FILTER_VALIDATE_IP sees a domain name. A real domain name always
     * ends with an alphabetic top-level label (RFC 3696 §2).
     */
    public function looksLikeAddress(string $host): bool
    {
        if ($host === '' || str_contains($host, ':')) {
            return false;
        }

        foreach (explode('.', $host) as $label) {
            if (preg_match('/^(?:0x[0-9a-f]*|[0-9]+)$/i', $label) !== 1) {
                return false;
            }
        }

        return true;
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

        if ($packed === false) {
            return true;
        }

        $first = ord($packed[0]);

        // Multicast ff00::/8, IPv4-mapped ::ffff:a.b.c.d checked as IPv4.
        if ($first === 0xFF) {
            return true;
        }

        if (substr($packed, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
            $mapped = inet_ntop(substr($packed, 12));

            return $mapped === false || $this->isPrivateAddress($mapped);
        }

        return false;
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

    protected function requireHttps(): bool
    {
        return (bool) $this->config->get('webhooks.url.require_https', true);
    }

    protected function allowPrivate(): bool
    {
        return (bool) $this->config->get('webhooks.url.allow_private', false);
    }

    protected function resolveDns(): bool
    {
        return (bool) $this->config->get('webhooks.url.resolve_dns', false);
    }
}
