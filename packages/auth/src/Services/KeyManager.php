<?php

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use RuntimeException;
use SupabaseLaravel\Auth\Models\SigningKey;

/**
 * ES256 (P-256) signing keys with the Supabase rotation states:
 *  - standby: generated ahead of time and already published in the JWKS so
 *    caches know it before it signs anything;
 *  - current: the one signing new tokens;
 *  - previous: no longer signs, still verifies tokens issued before the
 *    rotation (and stays in the JWKS);
 *  - retired: neither signs nor verifies.
 */
class KeyManager
{
    public function current(): SigningKey
    {
        $key = SigningKey::query()->where('status', SigningKey::CURRENT)->first();

        if ($key !== null) {
            return $key;
        }

        if (! config('supabase-auth.jwt.auto_generate_key', true)) {
            throw new RuntimeException('No current signing key: run `php artisan supabase-auth:keys rotate`.');
        }

        return $this->rotate();
    }

    public function generateStandby(): SigningKey
    {
        return SigningKey::query()->create($this->material());
    }

    /**
     * A fresh ES256 key, not stored: the attributes of a standby SigningKey.
     *
     * @return array{status: string, algorithm: string, private_key: string, public_jwk: array<string, string>}
     */
    protected function material(): array
    {
        $resource = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);

        if ($resource === false || ! openssl_pkey_export($resource, $pem)) {
            throw new RuntimeException('Unable to generate an EC key: '.(openssl_error_string() ?: 'unknown error'));
        }

        $details = openssl_pkey_get_details($resource);

        return [
            'status' => SigningKey::STANDBY,
            'algorithm' => 'ES256',
            'private_key' => $pem,
            'public_jwk' => [
                'kty' => 'EC',
                'crv' => 'P-256',
                'x' => self::base64url(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
                'y' => self::base64url(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
            ],
        ];
    }

    /**
     * standby -> current, current -> previous, previous -> retired. A standby
     * key is generated first when none is waiting.
     */
    public function rotate(): SigningKey
    {
        $standby = SigningKey::query()->where('status', SigningKey::STANDBY)->oldest()->first()
            ?? $this->generateStandby();

        SigningKey::query()->where('status', SigningKey::PREVIOUS)
            ->update(['status' => SigningKey::RETIRED, 'retired_at' => now()]);
        SigningKey::query()->where('status', SigningKey::CURRENT)
            ->update(['status' => SigningKey::PREVIOUS]);

        $standby->forceFill(['status' => SigningKey::CURRENT, 'activated_at' => now()])->save();

        return $standby;
    }

    /**
     * Keys that may verify a token: current and previous.
     */
    public function verifying(string $kid): ?SigningKey
    {
        // The `kid` comes from an unverified token header: one that is not a
        // key id of this application (the token of another issuer) is no key,
        // and must not reach the uuid column as a malformed value.
        if (! Str::isUuid($kid)) {
            return null;
        }

        return SigningKey::query()
            ->whereKey($kid)
            ->whereIn('status', [SigningKey::CURRENT, SigningKey::PREVIOUS])
            ->first();
    }

    /**
     * @return Collection<int, SigningKey>
     */
    public function published(): Collection
    {
        return SigningKey::query()
            ->whereIn('status', [SigningKey::CURRENT, SigningKey::PREVIOUS, SigningKey::STANDBY])
            ->orderByRaw("case status when 'current' then 0 when 'previous' then 1 else 2 end")
            ->get();
    }

    /**
     * Every key, the most recent first (the `list` of the keys command).
     *
     * @return Collection<int, SigningKey>
     */
    public function all(): Collection
    {
        return SigningKey::query()->orderByDesc('created_at')->get();
    }

    /**
     * @return array{keys: list<array<string, string>>}
     */
    public function jwks(): array
    {
        if (config('supabase-auth.jwt.auto_generate_key', true) && ! SigningKey::query()->where('status', SigningKey::CURRENT)->exists()) {
            $this->rotate();
        }

        return ['keys' => $this->published()->map(fn (SigningKey $key) => $key->toJwk())->values()->all()];
    }

    public static function base64url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64urlDecode(string $encoded): string|false
    {
        return base64_decode(strtr($encoded, '-_', '+/').str_repeat('=', (4 - strlen($encoded) % 4) % 4), true);
    }
}
