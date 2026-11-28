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
 * change is caught too, and the delivery connects to the very addresses
 * that were just checked (pinned(), CURLOPT_RESOLVE): a name that answers
 * differently a moment later (DNS rebinding) cannot move the request to
 * an internal address. Nothing is pinned when nothing is checked
 * (`allow_private` on, or `resolve_dns` off).
 *
 * https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html
 */
class UrlPolicy
{
    private const SUFFIXES = ['.localhost', '.local', '.internal', '.home.arpa', '.lan'];

    /**
     * The addresses each host resolved to when it was last accepted.
     *
     * @var array<string, list<string>>
     */
    private array $vetted = [];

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

        // `localhost.` is `localhost`: the final dot of a fully qualified name
        // must not get a host past the checks below.
        $host = $this->hostKey($parts['host']);
        unset($this->vetted[$host]);

        if ($this->allowPrivate()) {
            return null;
        }

        if ($reason = $this->rejectHost($host)) {
            return $reason;
        }

        // A literal address was judged above and is what the client connects to.
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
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

            $this->vetted[$host] = $addresses;
        }

        return null;
    }

    /**
     * Options of the HTTP client for a URL reject() just accepted: the
     * connection goes to the addresses that were checked, whatever the name
     * answers when the client asks again. Empty when there is nothing to
     * pin: a literal address, or a host that was not resolved by reject().
     *
     * @return array<string, mixed>
     */
    public function pinned(string $url): array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host']) || ! defined('CURLOPT_RESOLVE')) {
            return [];
        }

        $addresses = $this->vetted[$this->hostKey($parts['host'])] ?? [];

        if ($addresses === []) {
            return [];
        }

        // curl only honours an entry whose host and port are the ones it connects to.
        $port = $parts['port'] ?? (strtolower((string) ($parts['scheme'] ?? 'https')) === 'http' ? 80 : 443);
        $list = implode(',', array_map(static fn (string $address): string => str_contains($address, ':') ? "[{$address}]" : $address, $addresses));

        return ['curl' => [CURLOPT_RESOLVE => [$parts['host'].':'.$port.':'.$list]]];
    }

    private function hostKey(string $host): string
    {
        return rtrim(strtolower(trim($host, '[]')), '.');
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

        // Multicast ff00::/8.
        if (ord($packed[0]) === 0xFF) {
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
        return (bool) $this->config->get('webhooks.url.resolve_dns', true);
    }
}
