<?php

namespace SupabaseLaravel\Storage\Support;

use Illuminate\Support\Str;
use SupabaseLaravel\Storage\Exceptions\StorageException;

/**
 * Compact HS256 JWTs for signed URLs, as Supabase does:
 * payload {"url": "<bucket>/<name>", "iat": ..., "exp": ...}.
 *
 * Upload tokens add {"upload": true, "owner": "<id>", "upsert": bool}. The
 * secret is SUPABASE_STORAGE_SIGNING_KEY or a key derived from APP_KEY, so it
 * never equals a secret used elsewhere.
 */
final class UrlSigner
{
    /**
     * @param  array<string, mixed>  $claims
     */
    public function sign(string $bucketId, string $name, int $expiresIn, array $claims = []): string
    {
        $now = now()->getTimestamp();

        $payload = array_merge($claims, [
            'url' => $bucketId.'/'.$name,
            'iat' => $now,
            'exp' => $now + $expiresIn,
        ]);

        $header = $this->encode(['alg' => 'HS256', 'typ' => 'JWT']);
        $body = $this->encode($payload);

        return $header.'.'.$body.'.'.$this->signature($header.'.'.$body);
    }

    /**
     * Verify a token for the given object and return its claims.
     *
     * @return array<string, mixed>
     */
    public function verify(?string $token, string $bucketId, string $name): array
    {
        if (! is_string($token) || substr_count($token, '.') !== 2) {
            throw StorageException::invalidSignature('Invalid token');
        }

        [$header, $body, $signature] = explode('.', $token);

        if (! hash_equals($this->signature($header.'.'.$body), $signature)) {
            throw StorageException::invalidSignature();
        }

        $decodedHeader = $this->decode($header);

        if (($decodedHeader['alg'] ?? null) !== 'HS256') {
            throw StorageException::invalidSignature('Invalid token');
        }

        $claims = $this->decode($body);

        if (! is_int($claims['exp'] ?? null) || $claims['exp'] < now()->getTimestamp()) {
            throw StorageException::invalidSignature('The signed URL has expired');
        }

        if (! hash_equals($bucketId.'/'.$name, (string) ($claims['url'] ?? ''))) {
            throw StorageException::invalidSignature('The token does not match this object');
        }

        return $claims;
    }

    private function signature(string $data): string
    {
        return $this->base64UrlEncode(hash_hmac('sha256', $data, $this->secret(), true));
    }

    private function secret(): string
    {
        $configured = (string) config('supabase-storage.signing_key');

        if ($configured !== '') {
            return $configured;
        }

        $appKey = (string) config('app.key');

        if (Str::startsWith($appKey, 'base64:')) {
            $appKey = (string) base64_decode(substr($appKey, 7));
        }

        return hash_hmac('sha256', 'supabase-laravel/storage signed urls', $appKey, true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function encode(array $data): string
    {
        return $this->base64UrlEncode((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $segment): array
    {
        $json = base64_decode(strtr($segment, '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data)) {
            throw StorageException::invalidSignature('Invalid token');
        }

        return $data;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
