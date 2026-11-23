<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Sso;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SupabaseLaravel\Auth\Exceptions\SsoException;
use SupabaseLaravel\Auth\Support\UrlGuard;
use Throwable;

/**
 * The signing keys an issuer publishes (JWKS), for whoever verifies its
 * tokens: the ID token of an OpenID Connect provider, the access token of a
 * trusted third-party issuer.
 *
 * The set is cached. A `kid` that is not in the cached set is looked for in
 * a fresh copy (issuers rotate their keys), but at most once per
 * `jwks_refresh_seconds` and per JWKS: tokens with made-up key ids cannot
 * make the server fetch in a loop. The same window holds when nothing is
 * cached: one caller fetches, and a fetch that failed is not tried again
 * before the window ends (no key meanwhile), so an issuer that is down costs
 * one outbound call per window, not one per request. A set that could not be
 * refreshed when its time came is still used for `jwks_stale_seconds`.
 * Asymmetric algorithms only; the address goes through the URL guard, is
 * pinned, no redirect is followed and the answer has a bounded size.
 */
class JwksKeys
{
    /** Asymmetric only: with HS256 the "key" would be a shared secret. */
    public const ALGORITHMS = ['RS256' => 'RSA', 'ES256' => 'EC'];

    private const CACHE_PREFIX = 'supabase-auth:jwks:';

    public function __construct(private readonly UrlGuard $urls) {}

    public static function available(): bool
    {
        return class_exists(JWT::class);
    }

    /**
     * The key of the set that signed a token, or null when none matches.
     *
     * @throws SsoException when the set cannot be fetched
     */
    public function key(string $jwksUri, string $algorithm, ?string $kid): ?Key
    {
        if (! isset(self::ALGORITHMS[$algorithm])) {
            return null;
        }

        $cacheKey = self::CACHE_PREFIX.'keys:'.hash('sha256', $jwksUri);
        $marker = self::CACHE_PREFIX.'refreshed:'.hash('sha256', $jwksUri);
        $cached = Cache::get($cacheKey);
        $known = is_array($cached);
        // Past its time, the set is kept (see fetch()) but a fresh copy is due.
        $fresh = $known && Cache::has(self::CACHE_PREFIX.'fresh:'.hash('sha256', $jwksUri));
        $key = $known ? $this->pick(array_values(array_filter($cached, 'is_array')), $algorithm, $kid) : null;

        if ($key !== null && $fresh) {
            return $key;
        }

        // Cache::add is atomic: one fetch per window, whoever asks and
        // whatever is cached.
        $window = max(1, (int) config('supabase-auth.sso.jwks_refresh_seconds', 60));

        if (! Cache::add($marker, true, now()->addSeconds($window))) {
            return $key;
        }

        try {
            $keys = $this->fetch($jwksUri, $cacheKey);
        } catch (SsoException $exception) {
            // The marker stays: the failure is not tried again in this window.
            if ($known) {
                return $key;
            }

            throw $exception;
        }

        // Only the search for an unknown key id is held to one per window:
        // a first or a due fetch that worked does not use the window up.
        if (! $fresh) {
            Cache::forget($marker);
        }

        return $this->pick($keys, $algorithm, $kid);
    }

    public function forget(string $jwksUri): void
    {
        foreach (['keys:', 'fresh:', 'refreshed:'] as $entry) {
            Cache::forget(self::CACHE_PREFIX.$entry.hash('sha256', $jwksUri));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $keys
     */
    private function pick(array $keys, string $algorithm, ?string $kid): ?Key
    {
        $candidates = array_values(array_filter($keys, fn (array $jwk): bool => ($jwk['kty'] ?? null) === self::ALGORITHMS[$algorithm]
            && ($jwk['use'] ?? 'sig') === 'sig'
            && ($jwk['alg'] ?? $algorithm) === $algorithm
            && ($kid === null || ($jwk['kid'] ?? null) === $kid)));

        // Without a `kid` the token does not say which key: only an
        // unambiguous set is used.
        if (count($candidates) !== 1) {
            return null;
        }

        try {
            return JWK::parseKey($candidates[0], $algorithm);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws SsoException
     */
    private function fetch(string $jwksUri, string $cacheKey): array
    {
        if (($reason = $this->urls->reject($jwksUri)) !== null) {
            throw new SsoException('provider_misconfigured', detail: "{$jwksUri} is refused: {$reason}");
        }

        $limit = max(1024, (int) config('supabase-auth.sso.jwks_max_bytes', 262144));
        $tooLarge = false;

        try {
            $response = Http::timeout(max(1, (int) config('supabase-auth.sso.http_timeout', 10)))
                ->withoutRedirecting()
                ->acceptJson()
                // Stopped as soon as the answer is known to be (Content-Length)
                // or has become larger than the limit.
                ->withOptions($this->urls->pinned($jwksUri) + ['progress' => function (int $expected, int $received) use ($limit, &$tooLarge): bool {
                    return $tooLarge = $tooLarge || $expected > $limit || $received > $limit;
                }])
                ->get($jwksUri);
        } catch (Throwable $exception) {
            // An aborted transfer does not always come back as a ConnectionException.
            if (! $tooLarge && ! $exception instanceof ConnectionException && ! $exception instanceof RequestException) {
                throw $exception;
            }

            throw new SsoException('provider_unreachable', status: 502, detail: $tooLarge ? "{$jwksUri} answered more than {$limit} bytes." : $exception->getMessage());
        }

        if ((int) $response->header('Content-Length') > $limit || strlen($response->body()) > $limit) {
            throw new SsoException('provider_unreachable', status: 502, detail: "{$jwksUri} answered more than {$limit} bytes.");
        }

        $document = $response->json();

        if (! $response->successful() || ! is_array($document)) {
            throw new SsoException('provider_unreachable', status: 502, detail: "{$jwksUri} answered ".$response->status().'.');
        }

        $keys = array_values(array_filter((array) ($document['keys'] ?? []), 'is_array'));
        $ttl = max(60, (int) config('supabase-auth.sso.discovery_ttl_seconds', 3600));

        // Kept past its time, in case the fresh copy cannot be had then.
        Cache::put($cacheKey, $keys, now()->addSeconds($ttl + max(0, (int) config('supabase-auth.sso.jwks_stale_seconds', 86400))));
        Cache::put(self::CACHE_PREFIX.'fresh:'.hash('sha256', $jwksUri), true, now()->addSeconds($ttl));

        return $keys;
    }
}
