<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\StorageS3Key;
use App\Services\Vault\Vault;
use SupabaseLaravel\Storage\Contracts\S3CredentialResolver;
use SupabaseLaravel\Storage\S3\S3Credential;

/**
 * The S3 access keys of the storage endpoint: rows of storage_s3_keys
 * (perimeter, state), secret in the vault. A revoked or expired key is
 * refused BEFORE the vault is asked for anything.
 */
final class VaultS3Credentials implements S3CredentialResolver
{
    public const COMPONENT = 'storage-s3';

    public function __construct(private readonly Vault $vault) {}

    public static function secretName(string $accessKeyId): string
    {
        return 'storage.s3.'.$accessKeyId;
    }

    public function resolve(string $accessKeyId): ?S3Credential
    {
        if (preg_match('/^[A-Z0-9]{16,32}$/', $accessKeyId) !== 1) {
            return null;
        }

        $key = StorageS3Key::query()->where('access_key_id', $accessKeyId)->first();

        if ($key === null || ! $key->isUsable()) {
            return null;
        }

        $secret = $this->vault->get(self::secretName($accessKeyId), self::COMPONENT);

        if ($secret === null || $secret === '') {
            return null;
        }

        return new S3Credential(
            $key->access_key_id,
            $secret,
            array_values(array_filter((array) $key->buckets, 'is_string')),
            $key->read_only,
        );
    }

    /**
     * `last_used_at`, written at most once a minute per key.
     */
    public function used(S3Credential $credential): void
    {
        StorageS3Key::query()
            ->where('access_key_id', $credential->accessKeyId)
            ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<', now()->subMinute()))
            ->update(['last_used_at' => now()]);
    }
}
