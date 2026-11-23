<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\S3;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Verification of AWS Signature Version 4 for S3, written by hand (no
 * SDK): the `Authorization: AWS4-HMAC-SHA256 …` header and the presigned
 * URL (`X-Amz-*` query parameters).
 * https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-authenticating-requests.html
 *
 * Pure: it only sees the method, the RAW path and query string as the
 * client sent them, the headers and the clock. What it enforces:
 * - the scope is `<date>/<region>/s3/aws4_request`, with the date of the
 *   request and the region of the endpoint;
 * - `host` is signed, and so is every `x-amz-*` header the request carries
 *   (an unsigned `x-amz-copy-source` could otherwise be added on the way);
 * - the request time is within the clock tolerance (15 minutes) of now; a
 *   presigned URL is valid from its date (minus the tolerance) to its
 *   expiry, 7 days at most. A captured request is useless outside of that;
 * - the signature is compared in constant time.
 */
final class SignatureV4
{
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    public function __construct(
        private readonly string $region,
        private readonly int $clockSkew = 900,
        private readonly int $maxPresignTtl = 604800,
    ) {}

    /**
     * @param  array<string, string>  $headers  lower-case names
     * @param  Closure(string): (S3Credential|null)  $credentials
     *
     * @throws S3Exception
     */
    public function verify(string $method, string $rawPath, string $rawQuery, array $headers, Closure $credentials, DateTimeInterface $now): SignedRequest
    {
        $query = self::parseQuery($rawQuery);
        $authorization = $headers['authorization'] ?? '';
        $presigned = false;

        if (str_starts_with($authorization, self::ALGORITHM)) {
            $parts = $this->parseAuthorization($authorization);
            $amzDate = $headers['x-amz-date'] ?? '';
            $payloadHash = $headers['x-amz-content-sha256'] ?? '';

            if ($payloadHash === '') {
                throw S3Exception::invalidRequest('Missing required header for this request: x-amz-content-sha256');
            }

            // Nothing but a digest or a marker this endpoint knows how to
            // read: an unknown STREAMING-* body would be stored as it came.
            if (! in_array($payloadHash, SignedRequest::MARKERS, true) && preg_match('/^[0-9a-f]{64}$/', $payloadHash) !== 1) {
                throw S3Exception::invalidArgument('x-amz-content-sha256 must be UNSIGNED-PAYLOAD, a supported STREAMING-* marker or a valid SHA-256 value.');
            }
        } elseif (($this->first($query, 'X-Amz-Algorithm') ?? '') === self::ALGORITHM) {
            $presigned = true;
            $parts = [
                'credential' => (string) $this->first($query, 'X-Amz-Credential'),
                'signed_headers' => (string) $this->first($query, 'X-Amz-SignedHeaders'),
                'signature' => (string) $this->first($query, 'X-Amz-Signature'),
            ];
            $amzDate = (string) $this->first($query, 'X-Amz-Date');
            $payloadHash = SignedRequest::UNSIGNED;
        } else {
            throw S3Exception::accessDenied('Anonymous access is not allowed: sign the request with an S3 access key.');
        }

        if (preg_match('/^[0-9a-f]{64}$/', $parts['signature']) !== 1) {
            throw $presigned ? S3Exception::invalidQueryParameters('X-Amz-Signature is malformed.') : S3Exception::malformedAuthorization();
        }

        $credential = explode('/', $parts['credential']);

        if (count($credential) !== 5 || $credential[4] !== 'aws4_request' || $credential[3] !== 's3' || $credential[0] === '') {
            throw $presigned ? S3Exception::invalidQueryParameters('X-Amz-Credential is malformed.') : S3Exception::malformedAuthorization('The credential of the authorization header is malformed.');
        }

        [$accessKeyId, $scopeDate, $region] = $credential;

        if (! hash_equals($this->region, $region)) {
            throw S3Exception::malformedAuthorization("The region of the credential is wrong; expecting '{$this->region}'.");
        }

        $requestTime = DateTimeImmutable::createFromFormat('Ymd\THis\Z', $amzDate, new DateTimeZone('UTC'));

        if ($requestTime === false || $requestTime->format('Ymd\THis\Z') !== $amzDate || $requestTime->format('Ymd') !== $scopeDate) {
            throw $presigned ? S3Exception::invalidQueryParameters('X-Amz-Date is missing or does not match the credential scope.') : S3Exception::malformedAuthorization('x-amz-date is missing or does not match the credential scope.');
        }

        $signedHeaders = $parts['signed_headers'] === '' ? [] : explode(';', $parts['signed_headers']);

        if (! in_array('host', $signedHeaders, true) || $signedHeaders !== array_map('strtolower', $signedHeaders)) {
            throw $presigned ? S3Exception::invalidQueryParameters('The host header must be signed.') : S3Exception::malformedAuthorization('The host header must be signed.');
        }

        foreach ($headers as $name => $value) {
            if (str_starts_with($name, 'x-amz-') && ! in_array($name, $signedHeaders, true)) {
                throw S3Exception::accessDenied("There were headers present in the request which were not signed: {$name}");
            }
        }

        $this->assertFresh($requestTime, $now, $presigned, $query);

        $found = $credentials($accessKeyId);

        if (! $found instanceof S3Credential) {
            throw S3Exception::invalidAccessKey();
        }

        $scope = "{$scopeDate}/{$region}/s3/aws4_request";
        $canonical = implode("\n", [
            strtoupper($method),
            self::canonicalUri($rawPath),
            self::canonicalQuery($query, $presigned),
            self::canonicalHeaders($headers, $signedHeaders),
            implode(';', $signedHeaders),
            $payloadHash,
        ]);
        $stringToSign = implode("\n", [self::ALGORITHM, $amzDate, $scope, hash('sha256', $canonical)]);
        $signingKey = self::signingKey($found->secret, $scopeDate, $region);

        if (! hash_equals(hash_hmac('sha256', $stringToSign, $signingKey), $parts['signature'])) {
            throw S3Exception::signatureDoesNotMatch();
        }

        return new SignedRequest($found, $payloadHash, $presigned, $amzDate, $scope, $parts['signature'], $signingKey);
    }

    public static function signingKey(#[\SensitiveParameter] string $secret, string $date, string $region): string
    {
        $key = hash_hmac('sha256', $date, 'AWS4'.$secret, true);
        $key = hash_hmac('sha256', $region, $key, true);
        $key = hash_hmac('sha256', 's3', $key, true);

        return hash_hmac('sha256', 'aws4_request', $key, true);
    }

    /**
     * The path as AWS canonicalizes it for S3: each segment decoded then
     * encoded once (RFC 3986 unreserved characters only, upper-case hex),
     * the slashes kept, no segment removed. `%c3%a9` and a bare `!*'()`
     * sign as `%C3%A9` and `%21%2A%27%28%29`, as the SDKs do.
     */
    public static function canonicalUri(string $rawPath): string
    {
        if ($rawPath === '') {
            return '/';
        }

        return implode('/', array_map(static fn (string $segment): string => rawurlencode(rawurldecode($segment)), explode('/', $rawPath)));
    }

    /**
     * The raw query string as decoded [name, value] pairs, in order.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function parseQuery(string $rawQuery): array
    {
        $pairs = [];

        foreach (explode('&', $rawQuery) as $part) {
            if ($part === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $part, 2), 2, '');
            $pairs[] = [rawurldecode(str_replace('+', ' ', $name)), rawurldecode(str_replace('+', ' ', $value))];
        }

        return $pairs;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $query
     */
    private static function canonicalQuery(array $query, bool $presigned): string
    {
        $encoded = [];

        foreach ($query as [$name, $value]) {
            if ($presigned && $name === 'X-Amz-Signature') {
                continue;
            }

            $encoded[] = [rawurlencode($name), rawurlencode($value)];
        }

        usort($encoded, static fn (array $a, array $b): int => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]));

        return implode('&', array_map(static fn (array $pair): string => $pair[0].'='.$pair[1], $encoded));
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $signedHeaders
     */
    private static function canonicalHeaders(array $headers, array $signedHeaders): string
    {
        $lines = '';

        foreach ($signedHeaders as $name) {
            if (! array_key_exists($name, $headers)) {
                throw S3Exception::signatureDoesNotMatch();
            }

            $lines .= $name.':'.trim((string) preg_replace('/\s+/', ' ', $headers[$name]))."\n";
        }

        return $lines;
    }

    /**
     * @return array{credential: string, signed_headers: string, signature: string}
     */
    private function parseAuthorization(string $authorization): array
    {
        $fields = [];

        foreach (explode(',', substr($authorization, strlen(self::ALGORITHM))) as $field) {
            [$name, $value] = array_pad(explode('=', trim($field), 2), 2, '');
            $fields[$name] = $value;
        }

        if (! isset($fields['Credential'], $fields['SignedHeaders'], $fields['Signature'])) {
            throw S3Exception::malformedAuthorization();
        }

        return ['credential' => $fields['Credential'], 'signed_headers' => $fields['SignedHeaders'], 'signature' => $fields['Signature']];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $query
     */
    private function assertFresh(DateTimeImmutable $requestTime, DateTimeInterface $now, bool $presigned, array $query): void
    {
        $age = $now->getTimestamp() - $requestTime->getTimestamp();

        if (! $presigned) {
            if (abs($age) > $this->clockSkew) {
                throw S3Exception::requestTimeTooSkewed();
            }

            return;
        }

        $expires = $this->first($query, 'X-Amz-Expires');

        if ($expires === null || ! ctype_digit($expires) || (int) $expires < 1 || (int) $expires > $this->maxPresignTtl) {
            throw S3Exception::invalidQueryParameters("X-Amz-Expires must be between 1 and {$this->maxPresignTtl} seconds.");
        }

        if ($age < -$this->clockSkew) {
            throw S3Exception::accessDenied('Request is not yet valid.');
        }

        if ($age > (int) $expires) {
            throw S3Exception::accessDenied('Request has expired.');
        }
    }

    /**
     * @param  list<array{0: string, 1: string}>  $query
     */
    private function first(array $query, string $name): ?string
    {
        foreach ($query as [$key, $value]) {
            if ($key === $name) {
                return $value;
            }
        }

        return null;
    }
}
