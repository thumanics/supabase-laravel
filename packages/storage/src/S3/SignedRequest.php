<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\S3;

/**
 * A request whose AWS Signature Version 4 was verified: who signed it and
 * what the signature says of the body.
 */
final class SignedRequest
{
    public const UNSIGNED = 'UNSIGNED-PAYLOAD';

    public const STREAMING_SIGNED = 'STREAMING-AWS4-HMAC-SHA256-PAYLOAD';

    public const STREAMING_SIGNED_TRAILER = 'STREAMING-AWS4-HMAC-SHA256-PAYLOAD-TRAILER';

    public const STREAMING_UNSIGNED_TRAILER = 'STREAMING-UNSIGNED-PAYLOAD-TRAILER';

    /** The values of x-amz-content-sha256 that are not a hex digest. */
    public const MARKERS = [self::UNSIGNED, self::STREAMING_SIGNED, self::STREAMING_SIGNED_TRAILER, self::STREAMING_UNSIGNED_TRAILER];

    /**
     * @param  string  $payloadHash  UNSIGNED-PAYLOAD, a STREAMING-* marker or the hex SHA-256 the body must have
     * @param  string  $signingKey  raw derived key, for the chunk signatures of a streamed body
     */
    public function __construct(
        public readonly S3Credential $credential,
        public readonly string $payloadHash,
        public readonly bool $presigned,
        public readonly string $amzDate,
        public readonly string $scope,
        public readonly string $signature,
        #[\SensitiveParameter]
        public readonly string $signingKey,
    ) {}

    public function isStreaming(): bool
    {
        return str_starts_with($this->payloadHash, 'STREAMING-');
    }

    public function hasChunkSignatures(): bool
    {
        return in_array($this->payloadHash, [self::STREAMING_SIGNED, self::STREAMING_SIGNED_TRAILER], true);
    }

    /**
     * The hex digest the body must match, or null when the client did not sign it.
     */
    public function expectedBodyHash(): ?string
    {
        return preg_match('/^[0-9a-f]{64}$/', $this->payloadHash) === 1 ? $this->payloadHash : null;
    }
}
