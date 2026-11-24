<?php

namespace SupabaseLaravel\Storage\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Error rendered in the Supabase Storage shape:
 * {"statusCode": "404", "error": "not_found", "message": "Object not found"}.
 */
class StorageException extends RuntimeException
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function badRequest(string $message, string $code = 'invalid_request'): self
    {
        return new self(400, $code, $message);
    }

    public static function invalidKey(string $message = 'Invalid key'): self
    {
        return new self(400, 'invalid_key', $message);
    }

    public static function unauthenticated(): self
    {
        return new self(401, 'unauthorized', 'Authentication required');
    }

    public static function forbidden(string $message = 'You are not allowed to perform this action'): self
    {
        return new self(403, 'unauthorized', $message);
    }

    public static function bucketNotFound(): self
    {
        return new self(404, 'bucket_not_found', 'Bucket not found');
    }

    public static function objectNotFound(): self
    {
        return new self(404, 'not_found', 'Object not found');
    }

    public static function duplicate(string $message = 'The resource already exists'): self
    {
        return new self(409, 'duplicate', $message);
    }

    public static function payloadTooLarge(): self
    {
        return new self(413, 'payload_too_large', 'The object exceeded the maximum allowed size');
    }

    public static function quotaExceeded(): self
    {
        return new self(413, 'quota_exceeded', 'The storage quota is reached');
    }

    public static function invalidMimeType(string $mimeType): self
    {
        return new self(415, 'invalid_mime_type', "mime type {$mimeType} is not supported");
    }

    public static function invalidSignature(string $message = 'Invalid signature'): self
    {
        return new self(400, 'invalid_signature', $message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'statusCode' => (string) $this->status,
            'error' => $this->errorCode,
            'message' => $this->getMessage(),
        ], $this->status, $this->headers);
    }
}
