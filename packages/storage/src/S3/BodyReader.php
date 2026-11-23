<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\S3;

use RuntimeException;

/**
 * Copies the body of a signed S3 request to a local temporary file, bounded
 * while it streams, and checks it against what the signature promised:
 * - a hex `x-amz-content-sha256`: the bytes must hash to it;
 * - `aws-chunked` bodies (STREAMING-*): the chunk framing is removed (it
 *   must never be stored), and the signature of every chunk is verified
 *   when the chunks are signed. Trailers (checksums) are read and ignored.
 * https://docs.aws.amazon.com/AmazonS3/latest/API/sigv4-streaming.html
 */
final class BodyReader
{
    private const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /**
     * @param  resource  $in
     * @return string path of the temporary file (the caller unlinks it)
     *
     * @throws S3Exception
     */
    public static function toTemporaryFile($in, SignedRequest $signed, int $maxBytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sl-s3-');
        $out = $path === false ? false : fopen($path, 'wb');

        if ($path === false || $out === false) {
            throw new RuntimeException('Unable to create a temporary file');
        }

        try {
            if ($signed->isStreaming()) {
                self::copyChunked($in, $out, $signed, $maxBytes);
            } else {
                $hash = self::copyPlain($in, $out, $maxBytes);
                $expected = $signed->expectedBodyHash();

                if ($expected !== null && ! hash_equals($expected, $hash)) {
                    throw new S3Exception('XAmzContentSHA256Mismatch', 'The provided x-amz-content-sha256 header does not match what was computed.', 400);
                }
            }
        } catch (\Throwable $exception) {
            fclose($out);
            @unlink($path);

            throw $exception;
        }

        fclose($out);

        return $path;
    }

    /**
     * @param  resource  $in
     * @param  resource  $out
     */
    private static function copyPlain($in, $out, int $maxBytes): string
    {
        $context = hash_init('sha256');
        $total = 0;

        while (! feof($in)) {
            $buffer = fread($in, 65536);

            if ($buffer === false || $buffer === '') {
                break;
            }

            $total += strlen($buffer);

            if ($total > $maxBytes) {
                throw S3Exception::entityTooLarge();
            }

            hash_update($context, $buffer);
            fwrite($out, $buffer);
        }

        return hash_final($context);
    }

    /**
     * `<hex size>[;chunk-signature=<sig>]\r\n<data>\r\n` … `0[;chunk-signature=<sig>]\r\n[trailers]\r\n`
     *
     * @param  resource  $in
     * @param  resource  $out
     */
    private static function copyChunked($in, $out, SignedRequest $signed, int $maxBytes): void
    {
        $previous = $signed->signature;
        $total = 0;

        while (true) {
            $line = fgets($in, 4096);

            if ($line === false || ! str_ends_with($line, "\n")) {
                throw S3Exception::invalidRequest('The aws-chunked body is malformed.');
            }

            [$hexSize, $extension] = array_pad(explode(';', rtrim($line, "\r\n"), 2), 2, '');

            if ($hexSize === '' || ! ctype_xdigit($hexSize) || strlen($hexSize) > 8) {
                throw S3Exception::invalidRequest('The aws-chunked body is malformed.');
            }

            $size = (int) hexdec($hexSize);
            $total += $size;

            if ($total > $maxBytes) {
                throw S3Exception::entityTooLarge();
            }

            $context = hash_init('sha256');
            $left = $size;

            while ($left > 0) {
                $buffer = fread($in, min(65536, $left));

                if ($buffer === false || $buffer === '') {
                    throw S3Exception::invalidRequest('The aws-chunked body is incomplete.');
                }

                $left -= strlen($buffer);
                hash_update($context, $buffer);
                fwrite($out, $buffer);
            }

            if ($signed->hasChunkSignatures()) {
                $given = str_starts_with($extension, 'chunk-signature=') ? substr($extension, 16) : '';
                $expected = hash_hmac('sha256', implode("\n", [
                    'AWS4-HMAC-SHA256-PAYLOAD',
                    $signed->amzDate,
                    $signed->scope,
                    $previous,
                    self::EMPTY_HASH,
                    hash_final($context),
                ]), $signed->signingKey);

                if (! hash_equals($expected, $given)) {
                    throw S3Exception::signatureDoesNotMatch();
                }

                $previous = $expected;
            }

            if ($size === 0) {
                // Trailing headers (x-amz-checksum-…, x-amz-trailer-signature) up to the end.
                return;
            }

            $end = fread($in, 2);

            if ($end !== "\r\n") {
                throw S3Exception::invalidRequest('The aws-chunked body is malformed.');
            }
        }
    }
}
