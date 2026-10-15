<?php

namespace SupabaseLaravel\Storage\Support;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;
use SupabaseLaravel\Storage\Contracts\ImageTransformer;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Image\TransformOptions;
use SupabaseLaravel\Storage\Models\StorageObject;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

        $eTag = '"'.trim($object->eTag(), '"').'-'.$options->fingerprint().'"';

        if ($this->notModified($request, $eTag)) {
            return new Response('', 304, ['ETag' => $eTag, 'Cache-Control' => $this->cacheControl($object, $public)]);
        }

        $source = IncomingContent::copyStream($this->openStream($object), max($object->size(), 1));

        try {
            $image = $this->transformer->transform($source, $object->mimeType(), $options);
        } finally {
            @unlink($source);
        }

        $headers = $this->headers($request, $object, $public, $eTag);
        $headers['Content-Type'] = $image->mimeType;

        try {
            $content = (string) file_get_contents($image->path);
        } finally {
            @unlink($image->path);
        }

        $headers['Content-Length'] = (string) strlen($content);

        return new Response($content, 200, $headers);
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
        $disposition = $download !== null ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE;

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
