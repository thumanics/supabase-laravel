<?php

namespace SupabaseLaravel\Auth\Services;

/**
 * RFC 6238 time-based one-time passwords (HMAC-SHA1, base32 secrets), the
 * flavour every authenticator app speaks. No dependency: PHP's hash_hmac and
 * a base32 codec are all that is needed.
 */
class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function __construct(
        private readonly int $digits = 6,
        private readonly int $period = 30,
        private readonly int $window = 1,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (int) config('supabase-auth.mfa.totp.digits', 6),
            (int) config('supabase-auth.mfa.totp.period', 30),
            (int) config('supabase-auth.mfa.totp.window', 1),
        );
    }

    /**
     * A fresh 160-bit secret, base32 encoded (32 characters).
     */
    public function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    public function code(string $secret, ?int $timestamp = null): string
    {
        $counter = intdiv($timestamp ?? now()->getTimestamp(), $this->period);

        return $this->hotp(self::base32Decode($secret), $counter);
    }

    /**
     * Accepts the code of the current period and of `window` periods on
     * each side (clock drift).
     */
    public function verify(string $secret, string $code, ?int $timestamp = null): bool
    {
        return $this->matchingCounter($secret, $code, $timestamp) !== null;
    }

    /**
     * The time step the code belongs to, or null when it matches none of
     * the accepted ones. The caller remembers it to refuse a second use of
     * the same code (RFC 6238 §5.2).
     */
    public function matchingCounter(string $secret, string $code, ?int $timestamp = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (! ctype_digit($code) || strlen($code) !== $this->digits) {
            return null;
        }

        $key = self::base32Decode($secret);
        $counter = intdiv($timestamp ?? now()->getTimestamp(), $this->period);

        for ($offset = -$this->window; $offset <= $this->window; $offset++) {
            if (hash_equals($this->hotp($key, $counter + $offset), $code)) {
                return $counter + $offset;
            }
        }

        return null;
    }

    /**
     * Seconds during which a code of any accepted time step stays valid.
     */
    public function acceptanceSeconds(): int
    {
        return $this->period * (2 * $this->window + 2);
    }

    /**
     * otpauth:// URI consumed by authenticator apps (QR code payload).
     */
    public function uri(string $secret, string $issuer, string $account): string
    {
        $label = rawurlencode($issuer).':'.rawurlencode($account);

        return 'otpauth://totp/'.$label.'?'.http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => $this->digits,
            'period' => $this->period,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private function hotp(string $key, int $counter): string
    {
        $hash = hash_hmac('sha1', pack('J', $counter), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($binary % (10 ** $this->digits)), $this->digits, '0', STR_PAD_LEFT);
    }

    public static function base32Encode(string $binary): string
    {
        $bits = '';
        foreach (str_split($binary) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $encoded = '';
        foreach (str_split($bits, 5) as $chunk) {
            $encoded .= self::ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $encoded;
    }

    public static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(rtrim($encoded, '='));
        $bits = '';
        foreach (str_split($encoded) as $char) {
            $index = strpos(self::ALPHABET, $char);
            if ($index === false) {
                continue;
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        $binary = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $binary .= chr(bindec($byte));
            }
        }

        return $binary;
    }
}
