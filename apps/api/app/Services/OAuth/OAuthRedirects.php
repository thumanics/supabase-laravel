<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Models\OAuthClient;

/**
 * redirect_uri rules: registered URIs are compared for EXACT equality (no
 * prefix, no wildcard). The only leniency is RFC 8252 section 7.3: a public
 * client registered with an `http` loopback address may use any port.
 */
final class OAuthRedirects
{
    private const LOOPBACK_HOSTS = ['127.0.0.1', '[::1]', 'localhost'];

    /**
     * Whether a URI may be registered: absolute `https`, or `http` on a loopback
     * address; no fragment, no credentials, no whitespace or control characters.
     */
    public static function registrable(mixed $uri): bool
    {
        if (! is_string($uri) || $uri === '' || strlen($uri) > 2000 || preg_match('/[\x00-\x20\x7f\\\\*]/', $uri) === 1) {
            return false;
        }

        $parts = parse_url($uri);
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass']) || str_contains($uri, '#')) {
            return false;
        }

        $host = strtolower($parts['host']);

        if ($parts['scheme'] === 'https') {
            return $host !== '';
        }

        return $parts['scheme'] === 'http' && in_array($host, self::LOOPBACK_HOSTS, true);
    }

    /**
     * Whether the redirect_uri of an authorization request is one the client registered.
     */
    public static function matches(OAuthClient $client, string $requested): bool
    {
        if ($requested === '' || str_contains($requested, '#')) {
            return false;
        }

        foreach ($client->redirect_uris as $registered) {
            if ($registered === $requested) {
                return true;
            }

            if (! $client->isConfidential() && self::sameLoopback($registered, $requested)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Two `http` loopback URIs that differ by their port only.
     */
    private static function sameLoopback(string $registered, string $requested): bool
    {
        $a = parse_url($registered);
        $b = parse_url($requested);

        if ($a === false || $b === false || ($a['scheme'] ?? null) !== 'http' || ($b['scheme'] ?? null) !== 'http') {
            return false;
        }

        $hostA = strtolower((string) ($a['host'] ?? ''));
        $hostB = strtolower((string) ($b['host'] ?? ''));

        return in_array($hostA, self::LOOPBACK_HOSTS, true)
            && $hostA === $hostB
            && ! isset($b['user']) && ! isset($b['pass'])
            && ($a['path'] ?? '') === ($b['path'] ?? '')
            && ($a['query'] ?? '') === ($b['query'] ?? '');
    }
}
