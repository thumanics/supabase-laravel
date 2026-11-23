<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\S3;

use RuntimeException;
use SupabaseLaravel\Storage\Exceptions\StorageException;

/**
 * An error of the S3 endpoint, rendered as the S3 XML error document
 * (https://docs.aws.amazon.com/AmazonS3/latest/API/ErrorResponses.html).
 * The message never carries a disk key, a path or an internal detail.
 */
class S3Exception extends RuntimeException
{
    public function __construct(
        public readonly string $s3Code,
        string $message,
        public readonly int $status,
    ) {
        parent::__construct($message, $status);
    }

    public static function accessDenied(string $message = 'Access Denied'): self
    {
        return new self('AccessDenied', $message, 403);
    }

    public static function signatureDoesNotMatch(): self
    {
        return new self('SignatureDoesNotMatch', 'The request signature we calculated does not match the signature you provided.', 403);
    }

    public static function invalidAccessKey(): self
    {
        return new self('InvalidAccessKeyId', 'The access key id you provided does not exist in our records.', 403);
    }

    public static function malformedAuthorization(string $message = 'The authorization header is malformed.'): self
    {
        return new self('AuthorizationHeaderMalformed', $message, 400);
    }

    public static function invalidQueryParameters(string $message): self
    {
        return new self('AuthorizationQueryParametersError', $message, 400);
    }

    public static function requestTimeTooSkewed(): self
    {
        return new self('RequestTimeTooSkewed', 'The difference between the request time and the current time is too large.', 403);
    }

    public static function noSuchBucket(): self
    {
        return new self('NoSuchBucket', 'The specified bucket does not exist.', 404);
    }

    public static function noSuchKey(): self
    {
        return new self('NoSuchKey', 'The specified key does not exist.', 404);
    }

    public static function noSuchUpload(): self
    {
        return new self('NoSuchUpload', 'The specified multipart upload does not exist.', 404);
    }

    public static function invalidArgument(string $message = 'Invalid argument.'): self
    {
        return new self('InvalidArgument', $message, 400);
    }

    public static function invalidRequest(string $message): self
    {
        return new self('InvalidRequest', $message, 400);
    }

    public static function malformedXml(): self
    {
        return new self('MalformedXML', 'The XML you provided was not well-formed or did not validate against our published schema.', 400);
    }

    public static function notImplemented(): self
    {
        return new self('NotImplemented', 'This operation is not implemented.', 501);
    }

    public static function methodNotAllowed(): self
    {
        return new self('MethodNotAllowed', 'The specified method is not allowed against this resource.', 405);
    }

    public static function entityTooLarge(): self
    {
        return new self('EntityTooLarge', 'Your proposed upload exceeds the maximum allowed size.', 400);
    }

    public static function invalidRange(): self
    {
        return new self('InvalidRange', 'The requested range is not satisfiable.', 416);
    }

    /**
     * The storage errors in S3 words. The message of a storage error is
     * written for clients (never a path), and is kept.
     */
    public static function fromStorage(StorageException $exception): self
    {
        return match (true) {
            $exception->errorCode === 'bucket_not_found' => self::noSuchBucket(),
            $exception->status === 404 => self::noSuchKey(),
            $exception->status === 403, $exception->status === 401 => self::accessDenied(),
            $exception->status === 413 => self::entityTooLarge(),
            $exception->status === 415 => self::invalidRequest($exception->getMessage()),
            $exception->errorCode === 'invalid_key' => new self('InvalidArgument', $exception->getMessage(), 400),
            $exception->status === 409 => new self('OperationAborted', 'A conflicting operation is in progress on this resource.', 409),
            default => self::invalidRequest($exception->getMessage()),
        };
    }
}
