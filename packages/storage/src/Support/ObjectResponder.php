<?php

namespace SupabaseLaravel\Storage\Support;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SupabaseLaravel\Storage\Contracts\ImageTransformer;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Image\TransformOptions;
use SupabaseLaravel\Storage\Models\StorageObject;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Download responses: streamed from the disk (never loaded in memory), with
 * ETag / Last-Modified / Cache-Control, conditional 304 and optional image
 * transformation.
 */
class ObjectResponder
{
    public function __construct(
        private readonly ObjectStore $store,
        private readonly ImageTransformer $transformer,
    ) {}

    public function respond(Request $request, StorageObject $object, bool $public, ?TransformOptions $transform = null): SymfonyResponse
    {
        if ($transform !== null) {
            return $this->transformed($request, $object, $public, $transform);
        }

        $headers = $this->headers($request, $object, $public, $object->eTag());

        if ($this->notModified($request, $object->eTag())) {
            return new Response('', 304, array_intersect_key($headers, array_flip(['ETag', 'Cache-Control', 'Last-Modified'])));
        }

        $headers['Content-Length'] = (string) $object->size();

        if ($request->isMethod('HEAD')) {
            return new Response('', 200, $headers);
        }

        $disk = $this->store->disk();
        $key = $object->diskKey();

        return new StreamedResponse(function () use ($disk, $key): void {
            $stream = $disk->readStream($key);

            if (! is_resource($stream)) {
                throw new RuntimeException('Object bytes are missing on the storage disk');
            }

            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, $headers);
    }

    private function transformed(Request $request, StorageObject $object, bool $public, TransformOptions $options): SymfonyResponse
    {
        if (! (bool) config('supabase-storage.image_transformation.enabled', true) || ! $this->transformer->supports($object->mimeType())) {
            throw new StorageException(415, 'invalid_mime_type', 'Image transformation is not available for this object');
        }

        $options = $options->withFormat($this->negotiateFormat($request, $object, $options));
        $eTag = '"'.trim($object->eTag(), '"').'-'.$options->fingerprint().'"';
        $vary = ['Vary' => 'Accept'];

        if ($this->notModified($request, $eTag)) {
            return new Response('', 304, ['ETag' => $eTag, 'Cache-Control' => $this->cacheControl($object, $public)] + $vary);
        }

        $headers = $this->headers($request, $object, $public, $eTag) + $vary;
        $cacheKey = StorageObject::transformDirectoryFor($object->version).'/'.$options->cacheKey();
        $cached = $this->cached($cacheKey);

        if ($cached !== null) {
            $headers['Content-Type'] = $this->mimeOf($options->format, $object->mimeType());
            $headers['Content-Length'] = (string) $cached;

            return $this->streamed($cacheKey, $headers);
        }

        $source = IncomingContent::copyStream($this->openStream($object), max($object->size(), 1));

        try {
            $image = $this->transformer->transform($source, $object->mimeType(), $options);
        } finally {
            @unlink($source);
        }

        $headers['Content-Type'] = $image->mimeType;

        try {
            $content = (string) file_get_contents($image->path);
            $this->remember($cacheKey, $image->path);
        } finally {
            @unlink($image->path);
        }

        $headers['Content-Length'] = (string) strlen($content);

        return new Response($content, 200, $headers);
    }

    /**
     * Output format: an explicit one wins; `origin` keeps the source; otherwise
     * avif / webp when the Accept header lists them (never for GIF, which
     * would lose its animation).
     */
    private function negotiateFormat(Request $request, StorageObject $object, TransformOptions $options): string
    {
        if ($options->format !== null) {
            return $options->format;
        }

        if ($object->mimeType() === 'image/gif') {
            return 'origin';
        }

        $accept = strtolower((string) $request->headers->get('Accept'));

        foreach (['avif', 'webp'] as $format) {
            $mime = 'image/'.$format;

            if (str_contains($accept, $mime) && $mime !== $object->mimeType() && $this->transformer->canEncode($mime)) {
                return $format;
            }
        }

        return 'origin';
    }

    private function mimeOf(?string $format, string $sourceMime): string
    {
        return match ($format) {
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            default => $sourceMime,
        };
    }

    /**
     * Size of the cached transformation, or null when there is none.
     */
    private function cached(string $key): ?int
    {
        if (! (bool) config('supabase-storage.image_transformation.cache', true)) {
            return null;
        }

        try {
            $disk = $this->store->disk();

            return $disk->exists($key) ? $disk->size($key) : null;
        } catch (Throwable $e) {
            Log::warning('Image transformation cache could not be read', ['key' => $key, 'exception' => $e]);

            return null;
        }
    }

    private function remember(string $key, string $path): void
    {
        if (! (bool) config('supabase-storage.image_transformation.cache', true)) {
            return;
        }

        try {
            $this->store->writeFile($path, $key);
        } catch (Throwable $e) {
            Log::warning('Image transformation cache could not be written', ['key' => $key, 'exception' => $e]);
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function streamed(string $key, array $headers): StreamedResponse
    {
        $disk = $this->store->disk();

        return new StreamedResponse(function () use ($disk, $key): void {
            $stream = $disk->readStream($key);

            if (! is_resource($stream)) {
                throw new RuntimeException('Cached transformation is missing on the storage disk');
            }

            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, $headers);
    }

    /**
     * @return resource
     */
    private function openStream(StorageObject $object)
    {
        $stream = $this->store->disk()->readStream($object->diskKey());

        if (! is_resource($stream)) {
            throw StorageException::objectNotFound();
        }

        return $stream;
    }

    /**
     * @return array<string, string>
     */
    private function headers(Request $request, StorageObject $object, bool $public, string $eTag): array
    {
        $fileName = basename($object->name);
        $download = $request->query('download');
        $disposition = $request->query->has('download') ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE;

        if (is_string($download) && $download !== '' && $download !== 'true' && $download !== '1') {
            $fileName = mb_substr((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '_', $download), 0, 255);
        }

        $headers = [
            'Content-Type' => $object->mimeType(),
            'ETag' => $eTag,
            'Cache-Control' => $this->cacheControl($object, $public),
            'Last-Modified' => ($object->updated_at ?? now())->toRfc7231String(),
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $fileName, $this->asciiFallback($fileName)),
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($object->mimeType() !== 'application/pdf') {
            $headers['Content-Security-Policy'] = "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox";
        }

        return $headers;
    }

    private function cacheControl(StorageObject $object, bool $public): string
    {
        $directive = $object->cacheControl();

        return ($public ? 'public, ' : 'private, ').$directive;
    }

    private function notModified(Request $request, string $eTag): bool
    {
        $ifNoneMatch = $request->headers->get('If-None-Match');

        if ($ifNoneMatch === null || $eTag === '') {
            return false;
        }

        $candidates = array_map(static fn (string $tag): string => trim(preg_replace('/^W\//', '', trim($tag)) ?? ''), explode(',', $ifNoneMatch));

        return in_array($eTag, $candidates, true) || in_array('*', $candidates, true);
    }

    private function asciiFallback(string $fileName): string
    {
        $fallback = preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', $fileName);

        return $fallback === null || $fallback === '' ? 'file' : $fallback;
    }
}
