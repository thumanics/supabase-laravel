<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\S3;

use SupabaseLaravel\Storage\Contracts\S3CredentialResolver;

/**
 * Default resolver: no key exists, every S3 request is refused.
 */
final class NullCredentialResolver implements S3CredentialResolver
{
    public function resolve(string $accessKeyId): ?S3Credential
    {
        return null;
    }

    public function used(S3Credential $credential): void {}
}
