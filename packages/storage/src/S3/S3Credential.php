<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\S3;

/**
 * An S3 access key as the endpoint needs it: its secret (only ever held
 * in memory, for the time of the signature check) and its perimeter.
 */
final class S3Credential
{
    /**
     * @param  list<string>  $buckets  the only buckets the key reaches
     */
    public function __construct(
        public readonly string $accessKeyId,
        #[\SensitiveParameter]
        public readonly string $secret,
        public readonly array $buckets,
        public readonly bool $readOnly,
    ) {}

    public function reaches(string $bucketId): bool
    {
        return in_array($bucketId, $this->buckets, true);
    }
}
