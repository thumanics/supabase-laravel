<?php

declare(strict_types=1);

namespace App\Services\Studio\Ai;

use RuntimeException;
use SupabaseLaravel\Auth\Contracts\OutboundUrlGuard;
use SupabaseLaravel\Auth\Support\UrlGuard;

/**
 * Where the assistant may send a prompt: the base URL of the provider is
 * typed by an administrator, so it goes through the outbound guard of the
 * application at the moment of the call (link-local and metadata addresses
 * refused, the checked address pinned) and, unless
 * studio.ai.allow_private_networks, it must be https and reach a public
 * address. Same rules as the authentication webhooks (HttpHookRunner).
 */
class AiEndpointGuard
{
    public function __construct(
        private readonly OutboundUrlGuard $guard,
        private readonly UrlGuard $addresses,
    ) {}

    /**
     * The HTTP client options for a URL that may be called.
     *
     * @return array<string, mixed>
     *
     * @throws AiException
     */
    public function vet(string $url): array
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? trim(strtolower((string) ($parts['host'] ?? '')), '[]') : '';
        $private = (bool) config('studio.ai.allow_private_networks', false);

        if ($host === '' || ! in_array($scheme, ['https', 'http'], true)) {
            throw new AiException('unsafe_url', 422);
        }

        if ($scheme !== 'https' && ! $private) {
            throw new AiException('unsafe_url', 422);
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new AiException('unsafe_url', 422);
        }

        try {
            $options = $this->guard->options($url);
        } catch (RuntimeException $exception) {
            throw new AiException('unsafe_url', 422, [], $exception);
        }

        if (! $private) {
            foreach ($this->reached($host, $options) as $address) {
                if ($this->addresses->isPrivateAddress($address)) {
                    throw new AiException('unsafe_url', 422);
                }
            }
        }

        return $options;
    }

    /**
     * The addresses the call will connect to: the ones the guard pinned, or
     * the host itself when it is a literal address.
     *
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function reached(string $host, array $options): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $pins = defined('CURLOPT_RESOLVE') ? (array) ($options['curl'][CURLOPT_RESOLVE] ?? []) : [];
        $addresses = [];

        foreach ($pins as $pin) {
            // host:port:address[,address]; an IPv6 address is in brackets.
            $list = is_string($pin) ? (explode(':', $pin, 3)[2] ?? '') : '';

            foreach (explode(',', $list) as $address) {
                $address = trim($address, '[] ');

                if ($address !== '') {
                    $addresses[] = $address;
                }
            }
        }

        // Nothing pinned: the name cannot be vouched for.
        if ($addresses === []) {
            throw new AiException('unsafe_url', 422);
        }

        return $addresses;
    }
}
