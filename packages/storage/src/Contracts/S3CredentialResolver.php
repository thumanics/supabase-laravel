<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Contracts;

use SupabaseLaravel\Storage\S3\S3Credential;

/**
 * Where the S3 endpoint finds an access key. The package keeps no key
 * itself: the application binds a resolver (`supabase-storage.s3.resolver`)
 * that reads them from its own store, the secret from an encrypted vault.
 */
interface S3CredentialResolver
{
    /**
     * The key, or null when it does not exist, was revoked or has expired
     * (the endpoint answers the same InvalidAccessKeyId to the three).
     */
    public function resolve(string $accessKeyId): ?S3Credential;

    /**
     * Called once a request signed with the key was accepted.
     */
    public function used(S3Credential $credential): void;
}
