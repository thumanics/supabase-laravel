<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Support;

/**
 * Where a browser may be sent back after a link of an e-mail or an OAuth
 * sign-in (GoTrue `redirect_to`): the requested URL when its origin (and
 * path prefix, if the entry has one) is on `supabase-auth.redirect_allow_list`,
 * else the default page, as GoTrue falls back to its SITE_URL. Never a URL
 * a browser could read differently from parse_url().
 */
final class RedirectTarget
{
    public static function resolve(mixed $requested, string $default): string
    {
        return self::allowed($requested) ? (string) $requested : $default;
    }

    public static function allowed(mixed $requested): bool
    {
        if (! is_string($requested) || $requested === '' || strlen($requested) > 2048) {
            return false;
        }

        if (preg_match('/[\x00-\x20\x7f\\\\]/', $requested) === 1) {
            return false;
        }

        $target = self::origin($requested);

        if ($target === null || str_contains($target['path'], '..') || stripos($target['path'], '%2e') !== false) {
            return false;
        }

        foreach ((array) config('supabase-auth.redirect_allow_list', []) as $entry) {
            $allowed = is_string($entry) ? self::origin($entry) : null;

            if ($allowed === null || $allowed['origin'] !== $target['origin']) {
                continue;
            }

            $prefix = rtrim($allowed['path'], '/');

            if ($prefix === '' || $target['path'] === $prefix || str_starts_with($target['path'], $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The URL with `$query` added to its query string.
     *
     * @param  array<string, string>  $query
     */
    public static function withQuery(string $url, array $query): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query($query);
    }

    /**
     * The URL with `$fragment` as its fragment (GoTrue implicit flow).
     *
     * @param  array<string, string|int>  $fragment
     */
    public static function withFragment(string $url, array $fragment): string
    {
        return explode('#', $url, 2)[0].'#'.http_build_query($fragment);
    }

    /**
     * @return array{origin: string, path: string}|null
     */
    private static function origin(string $url): ?array
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return ['origin' => $scheme.'://'.strtolower($parts['host']).':'.$port, 'path' => $parts['path'] ?? ''];
    }
}
