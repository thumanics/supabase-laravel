<?php

namespace SupabaseLaravel\Storage\Support;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use SupabaseLaravel\Storage\Exceptions\StorageException;

/**
 * Body of an upload request copied to a local temporary file, size bounded
 * while streaming. Accepts what supabase-js sends: multipart/form-data (file
 * field `file` or the first file, plus `cacheControl` / `metadata` fields) or
 * the raw bytes with their Content-Type.
 */
final class IncomingContent
{
    private bool $ownsFile;

    /**
     * @param  array<string, mixed>|null  $userMetadata
     */
    private function __construct(
        public readonly string $path,
        public readonly ?string $declaredMimeType,
        public readonly ?string $cacheControl,
        public readonly ?array $userMetadata,
        bool $ownsFile,
    ) {
        $this->ownsFile = $ownsFile;
    }

    public static function fromRequest(Request $request, int $maxBytes): self
    {
        $declaredLength = $request->headers->get('Content-Length');

        if (is_numeric($declaredLength) && (int) $declaredLength > $maxBytes + 64 * 1024 && ! self::isMultipart($request)) {
            throw StorageException::payloadTooLarge();
        }

        $cacheControl = $request->headers->get('Cache-Control');
        $userMetadata = self::decodeMetadata($request->headers->get('x-metadata'));

        if (self::isMultipart($request)) {
            $file = $request->file('file') ?? collect($request->allFiles())->flatten()->first();

            if (! $file instanceof UploadedFile) {
                throw StorageException::badRequest('No file was sent', 'invalid_request');
            }

            if (! $file->isValid()) {
                if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                    throw StorageException::payloadTooLarge();
                }

                throw StorageException::badRequest('The file upload failed', 'invalid_request');
            }

            if ((int) $file->getSize() > $maxBytes) {
                throw StorageException::payloadTooLarge();
            }

            $formCache = $request->input('cacheControl');
            $formMetadata = self::decodeMetadata($request->input('metadata'));

            return new self(
                (string) $file->getRealPath(),
                $file->getClientMimeType(),
                is_string($formCache) && $formCache !== '' ? $formCache : $cacheControl,
                $formMetadata ?? $userMetadata,
                false,
            );
        }

        $path = self::copyStream($request->getContent(true), $maxBytes);

        return new self($path, $request->headers->get('Content-Type'), $cacheControl, $userMetadata, true);
    }

    /**
     * Copy a stream into a temporary file, refusing more than $maxBytes.
     *
     * @param  resource  $in
     */
    public static function copyStream($in, int $maxBytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sl-storage-');

        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary file');
        }

        $out = fopen($path, 'wb');

        if ($out === false) {
            @unlink($path);

            throw new RuntimeException('Unable to open a temporary file');
        }

        try {
            $copied = stream_copy_to_stream($in, $out, $maxBytes + 1);
        } finally {
            fclose($out);

            if (is_resource($in)) {
                fclose($in);
            }
        }

        if ($copied === false) {
            @unlink($path);

            throw new RuntimeException('Unable to read the request body');
        }

        if ($copied > $maxBytes) {
            @unlink($path);

            throw StorageException::payloadTooLarge();
        }

        return $path;
    }

    public function cleanup(): void
    {
        if ($this->ownsFile) {
            @unlink($this->path);
            $this->ownsFile = false;
        }
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    private static function isMultipart(Request $request): bool
    {
        return $request->allFiles() !== [] || str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'multipart/form-data');
    }

    /**
     * Custom metadata sent as JSON (or base64 of JSON).
     *
     * @return array<string, mixed>|null
     */
    public static function decodeMetadata(mixed $value): ?array
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $decoded = json_decode($value, true);

        if ($decoded === null && base64_decode($value, true) !== false) {
            $decoded = json_decode((string) base64_decode($value, true), true);
        }

        if (! is_array($decoded) || strlen($value) > 8192) {
            throw StorageException::badRequest('metadata must be a JSON object', 'invalid_request');
        }

        return $decoded;
    }
}
