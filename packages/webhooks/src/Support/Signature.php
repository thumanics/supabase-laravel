<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Support;

/**
 * `t=<unix time>,v1=<hex HMAC-SHA256(secret, "<t>.<body>")>`, the scheme
 * Stripe documents (https://docs.stripe.com/webhooks#verify-manually):
 * the timestamp is part of the signed message, so a receiver that checks
 * it against its clock (`tolerance`) rejects a replayed request.
 *
 * The receiver verifies the RAW body bytes it received, before any JSON
 * parsing, with a constant-time comparison.
 */
final class Signature
{
    public const SCHEME = 'v1';

    public static function sign(string $secret, string $body, int $timestamp): string
    {
        return sprintf('t=%d,%s=%s', $timestamp, self::SCHEME, self::digest($secret, $body, $timestamp));
    }

    public static function digest(string $secret, string $body, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * True when the header carries a valid v1 signature of $body for
     * $secret and its timestamp is within $tolerance seconds of $now.
     */
    public static function verify(string $secret, string $body, string $header, int $tolerance = 300, ?int $now = null): bool
    {
        $parts = self::parse($header);

        if ($parts === null) {
            return false;
        }

        if ($tolerance > 0 && abs(($now ?? time()) - $parts['timestamp']) > $tolerance) {
            return false;
        }

        $expected = self::digest($secret, $body, $parts['timestamp']);

        foreach ($parts['signatures'] as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{timestamp: int, signatures: list<string>}|null
     */
    public static function parse(string $header): ?array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $item) {
            $pair = explode('=', trim($item), 2);

            if (count($pair) !== 2) {
                continue;
            }

            [$key, $value] = $pair;

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === self::SCHEME && ctype_xdigit($value)) {
                $signatures[] = strtolower($value);
            }
        }

        if ($timestamp === null || $signatures === []) {
            return null;
        }

        return ['timestamp' => $timestamp, 'signatures' => $signatures];
    }
}
