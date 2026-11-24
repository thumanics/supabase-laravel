<?php

namespace SupabaseLaravel\Auth\Services;

use SupabaseLaravel\Auth\Models\SigningKey;

/**
 * Compact JWS with ES256, signed by the current key and verified by the
 * current or previous one. The signature is the JOSE raw R||S form (64
 * bytes), converted from / to the DER sequence OpenSSL produces.
 */
class Jwt
{
    public function __construct(private readonly KeyManager $keys) {}

    /**
     * @param  array<string, mixed>  $claims
     */
    public function encode(array $claims, ?SigningKey $key = null): string
    {
        $key ??= $this->keys->current();

        $header = KeyManager::base64url((string) json_encode(['alg' => 'ES256', 'typ' => 'JWT', 'kid' => $key->id]));
        $payload = KeyManager::base64url((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
        $input = $header.'.'.$payload;

        $private = openssl_pkey_get_private($key->private_key);
        if ($private === false || ! openssl_sign($input, $der, $private, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Unable to sign the token.');
        }

        return $input.'.'.KeyManager::base64url(self::derToRaw($der));
    }

    /**
     * Claims of a token whose signature, issuer, audience and lifetime are
     * valid; null otherwise.
     *
     * @return array<string, mixed>|null
     */
    public function decode(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$header64, $payload64, $signature64] = $parts;

        $header = json_decode((string) KeyManager::base64urlDecode($header64), true);
        $claims = json_decode((string) KeyManager::base64urlDecode($payload64), true);
        $signature = KeyManager::base64urlDecode($signature64);

        if (! is_array($header) || ! is_array($claims) || $signature === false || strlen($signature) !== 64) {
            return null;
        }

        if (($header['alg'] ?? null) !== 'ES256' || ! is_string($header['kid'] ?? null)) {
            return null;
        }

        $key = $this->keys->verifying($header['kid']);
        if ($key === null) {
            return null;
        }

        $public = openssl_pkey_get_public($this->publicPem($key));
        if ($public === false) {
            return null;
        }

        if (openssl_verify($header64.'.'.$payload64, self::rawToDer($signature), $public, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }

        $leeway = (int) config('supabase-auth.jwt.leeway_seconds', 5);
        $now = now()->getTimestamp();

        if (isset($claims['exp']) && (int) $claims['exp'] + $leeway <= $now) {
            return null;
        }
        if (isset($claims['nbf']) && (int) $claims['nbf'] - $leeway > $now) {
            return null;
        }
        if (($claims['iss'] ?? null) !== config('supabase-auth.jwt.issuer')) {
            return null;
        }
        // Several projects on one installation: a token only counts in the
        // project it names, even if the signing key were shared. A token
        // without the claim is refused when the project requires it.
        $ref = config('supabase-auth.jwt.ref');
        if (is_string($ref) && $ref !== '') {
            $claimed = $claims['ref'] ?? null;
            if ($claimed === null ? (bool) config('supabase-auth.jwt.ref_required', true) : $claimed !== $ref) {
                return null;
            }
        }
        $aud = $claims['aud'] ?? null;
        $expectedAud = config('supabase-auth.jwt.audience');
        if ($expectedAud !== null && ! in_array($expectedAud, (array) $aud, true)) {
            return null;
        }

        return $claims;
    }

    private function publicPem(SigningKey $key): string
    {
        $private = openssl_pkey_get_private($key->private_key);
        if ($private === false) {
            return '';
        }

        return (string) (openssl_pkey_get_details($private)['key'] ?? '');
    }

    /**
     * DER ECDSA-Sig-Value (SEQUENCE of two INTEGERs) -> R||S, 32 bytes each.
     */
    public static function derToRaw(string $der): string
    {
        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += ord($der[1]) & 0x7F;
        }

        $read = function () use ($der, &$offset): string {
            $offset++; // 0x02
            $length = ord($der[$offset++]);
            $value = substr($der, $offset, $length);
            $offset += $length;
            $value = ltrim($value, "\0");

            return str_pad($value, 32, "\0", STR_PAD_LEFT);
        };

        $r = $read();
        $s = $read();

        return $r.$s;
    }

    public static function rawToDer(string $raw): string
    {
        $encode = function (string $value): string {
            $value = ltrim($value, "\0");
            if ($value === '' || ord($value[0]) & 0x80) {
                $value = "\0".$value;
            }

            return "\x02".chr(strlen($value)).$value;
        };

        $body = $encode(substr($raw, 0, 32)).$encode(substr($raw, 32, 32));

        return "\x30".chr(strlen($body)).$body;
    }
}
