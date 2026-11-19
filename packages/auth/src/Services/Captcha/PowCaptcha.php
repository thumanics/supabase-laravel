<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Captcha;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use SupabaseLaravel\Auth\Contracts\CaptchaVerifier;

/**
 * Self-hosted proof of work, the scheme of ALTCHA (https://altcha.org):
 * no third party, no dependency.
 *
 * issue(): the server draws a secret number n <= maxnumber and a salt that
 * carries its expiry (`<random>?expires=<unix>`), publishes
 * challenge = sha256(salt . n) and signature = HMAC(challenge) with a key
 * derived from the application key. The browser finds n by brute force.
 *
 * verify(): the token is base64(JSON) of the challenge plus `number`. The
 * HMAC proves the challenge is ours (nobody can pick an easy one), the
 * expiry sits in the salt, which the challenge hash covers (changing it
 * would need a new preimage), sha256(salt . number) must equal the
 * challenge, and a challenge is accepted once: its hash is kept in the
 * cache until it expires.
 */
final class PowCaptcha implements CaptchaVerifier
{
    public const ALGORITHM = 'SHA-256';

    public function __construct(
        private readonly Config $config,
        private readonly Cache $cache,
    ) {}

    /**
     * @return array{algorithm: string, challenge: string, salt: string, maxnumber: int, signature: string}
     */
    public function issue(): array
    {
        $maxnumber = $this->maxnumber();
        // The `&` closes the expiry: without it the digits of the expiry and
        // those of the number run together, and a solver could move digits
        // from one to the other (same hash) to push the expiry centuries ahead.
        $salt = bin2hex(random_bytes(12)).'?expires='.(now()->getTimestamp() + $this->ttl()).'&';
        $challenge = hash('sha256', $salt.random_int(0, $maxnumber));

        return [
            'algorithm' => self::ALGORITHM,
            'challenge' => $challenge,
            'salt' => $salt,
            'maxnumber' => $maxnumber,
            'signature' => $this->sign($challenge),
        ];
    }

    public function verify(string $token, ?string $ip = null): bool
    {
        $payload = $this->decode($token);
        if ($payload === null) {
            return false;
        }

        ['challenge' => $challenge, 'salt' => $salt, 'number' => $number, 'signature' => $signature] = $payload;

        if (! hash_equals($this->sign($challenge), $signature)) {
            return false;
        }

        $now = now()->getTimestamp();
        if (! preg_match('/\?expires=(\d{1,12})&$/', $salt, $match)) {
            return false;
        }
        $expires = (int) $match[1];
        // Never in the past, never further than a challenge we issue now.
        if ($expires < $now || $expires > $now + $this->ttl()) {
            return false;
        }

        if (! hash_equals($challenge, hash('sha256', $salt.$number))) {
            return false;
        }

        // Single use, atomic: only the first request to add the mark passes.
        // The mark lives until the challenge expires, at most one TTL.
        return $this->cache->add('supabase-auth.captcha.pow.'.hash('sha256', $challenge), 1, max(1, min($this->ttl(), $expires - $now)));
    }

    /**
     * @return array{challenge: string, salt: string, number: int, signature: string}|null
     */
    private function decode(string $token): ?array
    {
        if ($token === '' || strlen($token) > 2048) {
            return null;
        }

        $json = base64_decode($token, true);
        $data = $json === false ? null : json_decode($json, true);

        if (! is_array($data)
            || ($data['algorithm'] ?? null) !== self::ALGORITHM
            || ! is_string($data['challenge'] ?? null)
            || ! is_string($data['salt'] ?? null)
            || ! is_string($data['signature'] ?? null)
            || ! is_int($data['number'] ?? null)
            || $data['number'] < 0) {
            return null;
        }

        return [
            'challenge' => $data['challenge'],
            'salt' => $data['salt'],
            'number' => $data['number'],
            'signature' => $data['signature'],
        ];
    }

    private function sign(string $challenge): string
    {
        return hash_hmac('sha256', $challenge, $this->key());
    }

    /** A key of its own, derived from the application key. */
    private function key(): string
    {
        $key = (string) $this->config->get('app.key', '');
        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        return hash_hmac('sha256', 'supabase-auth.captcha.pow', $key, true);
    }

    private function maxnumber(): int
    {
        return max(1, (int) $this->config->get('supabase-auth.captcha.pow.maxnumber', 50000));
    }

    private function ttl(): int
    {
        return max(10, (int) $this->config->get('supabase-auth.captcha.pow.ttl_seconds', 300));
    }
}
