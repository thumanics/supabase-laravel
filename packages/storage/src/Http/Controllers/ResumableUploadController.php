<?php

namespace SupabaseLaravel\Storage\Http\Controllers;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Models\ResumableUpload;
use SupabaseLaravel\Storage\Support\IncomingContent;
use SupabaseLaravel\Storage\Support\ObjectStore;
use SupabaseLaravel\Storage\Support\PathGuard;
use Throwable;

/**
 * TUS 1.0.0 server (core + creation + creation-with-upload + termination +
 * expiration) at /storage/v1/upload/resumable, compatible with tus-js-client /
 * Uppy as used with Supabase (Upload-Metadata: bucketName, objectName,
 * contentType, cacheControl, metadata; header x-upsert).
 *
 * Reuses the apps/api chunk model: each PATCH body is a bounded chunk stored
 * as a numbered part on the private disk; once the declared length is
 * reached, the parts are concatenated under a lock into a local temporary
 * file whose real MIME type is sniffed before the object is created.
 */
class ResumableUploadController extends Controller
{
    private const TUS_VERSION = '1.0.0';

    private const CHUNK_TYPE = 'application/offset+octet-stream';

    public function __construct(private readonly ObjectStore $store) {}

    /**
     * OPTIONS /upload/resumable: capability discovery.
     */
    public function options(): Response
    {
        return $this->tus(new Response('', 204), [
            'Tus-Version' => self::TUS_VERSION,
            'Tus-Extension' => 'creation,creation-with-upload,termination,expiration',
            'Tus-Max-Size' => (string) config('supabase-storage.max_file_size'),
        ]);
    }

    /**
     * POST /upload/resumable: create an upload.
     */
    public function create(Request $request): Response
    {
        $this->assertTusVersion($request);

        $length = $request->headers->get('Upload-Length');

        if ($length === null || ! ctype_digit($length)) {
            throw StorageException::badRequest('Upload-Length header is required (deferred length is not supported)');
        }

        $metadata = $this->parseMetadata((string) $request->headers->get('Upload-Metadata'));
        $user = $request->user();
        $bucket = $this->store->visibleBucket((string) ($metadata['bucketName'] ?? ''), $user);
        $name = PathGuard::objectName((string) ($metadata['objectName'] ?? ''));
        $upsert = strtolower((string) $request->headers->get('x-upsert')) === 'true';

        if ((int) $length > $bucket->effectiveSizeLimit()) {
            throw StorageException::payloadTooLarge();
        }

        $this->store->assertCanWrite($bucket, $name, $user, $upsert);

        $ownerId = (string) $user?->getAuthIdentifier();
        $this->purgeExpired($ownerId);

        $pending = ResumableUpload::query()->where('owner_id', $ownerId)->count();

        if ($pending >= (int) config('supabase-storage.resumable.max_pending_per_user', 10)) {
            throw new StorageException(429, 'too_many_uploads', 'Too many unfinished uploads. Finish or cancel the previous ones.');
        }

        $upload = ResumableUpload::query()->create([
            'bucket_id' => $bucket->id,
            'object_name' => $name,
            'owner_id' => $ownerId,
            'upload_length' => (int) $length,
            'upload_offset' => 0,
            'parts' => 0,
            'upsert' => $upsert,
            'metadata' => $this->uploadMetadata($metadata),
            'expires_at' => now()->addMinutes((int) config('supabase-storage.resumable.ttl_minutes', 1440)),
        ]);

        $withContent = strtolower((string) $request->headers->get('Content-Type')) === self::CHUNK_TYPE;

        if (! $withContent && $request->getContent() !== '') {
            $this->discard($upload);

            throw new StorageException(415, 'invalid_content_type', 'Content-Type must be application/offset+octet-stream');
        }

        try {
            if ($withContent) {
                $this->appendChunk($upload, $request, true);
            } elseif ($upload->upload_length === 0) {
                $this->finalize($upload, $request);
            }
        } catch (Throwable $e) {
            if ($upload->exists) {
                $this->discard($upload);
            }

            throw $e;
        }

        return $this->tus(new Response('', 201), [
            'Location' => $this->location($upload),
            'Upload-Offset' => (string) $upload->upload_offset,
            'Upload-Expires' => $upload->expires_at->toRfc7231String(),
        ]);
    }

    /**
     * HEAD /upload/resumable/{id}: current offset.
     */
    public function show(Request $request, string $id): Response
    {
        $upload = $this->upload($request, $id);

        return $this->tus(new Response('', 200), [
            'Upload-Offset' => (string) $upload->upload_offset,
            'Upload-Length' => (string) $upload->upload_length,
            'Upload-Expires' => $upload->expires_at->toRfc7231String(),
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * PATCH /upload/resumable/{id}: append one chunk at Upload-Offset.
     */
    public function patch(Request $request, string $id): Response
    {
        $this->assertTusVersion($request);

        if (strtolower((string) $request->headers->get('Content-Type')) !== self::CHUNK_TYPE) {
            throw new StorageException(415, 'invalid_content_type', 'Content-Type must be application/offset+octet-stream');
        }

        $offset = $request->headers->get('Upload-Offset');

        if ($offset === null || ! ctype_digit($offset)) {
            throw StorageException::badRequest('Upload-Offset header is required');
        }

        $upload = $this->upload($request, $id);
        $lock = Cache::lock('supabase-storage:tus:'.$upload->id, 120);

        if (! $lock->get()) {
            throw new StorageException(423, 'locked', 'Another request is writing this upload');
        }

        try {
            $upload->refresh();

            if ((int) $offset !== $upload->upload_offset) {
                throw new StorageException(409, 'offset_mismatch', 'Upload-Offset does not match the current offset', [
                    'Upload-Offset' => (string) $upload->upload_offset,
                    'Tus-Resumable' => self::TUS_VERSION,
                ]);
            }

            $this->appendChunk($upload, $request, false);

            return $this->tus(new Response('', 204), [
                'Upload-Offset' => (string) $upload->upload_offset,
                'Upload-Expires' => $upload->expires_at->toRfc7231String(),
            ]);
        } finally {
            $this->release($lock);
        }
    }

    /**
     * Store the request body as the next part, then assemble the object once
     * the declared length is reached. An empty body is refused unless the
     * upload was just created (creation-with-upload without a first chunk).
     */
    private function appendChunk(ResumableUpload $upload, Request $request, bool $allowEmpty): void
    {
        $remaining = $upload->upload_length - $upload->upload_offset;
        $maxChunk = min($remaining, (int) config('supabase-storage.resumable.chunk_max_bytes', 6 * 1024 * 1024));

        $chunk = IncomingContent::copyStream($request->getContent(true), $maxChunk);

        try {
            clearstatcache(true, $chunk);
            $size = (int) filesize($chunk);

            if ($size === 0) {
                if (! $allowEmpty) {
                    throw StorageException::badRequest('Empty chunk');
                }

                if ($upload->upload_length === 0) {
                    $this->finalize($upload, $request);
                }

                return;
            }

            $this->store->writeFile($chunk, $upload->partKey($upload->parts));
        } finally {
            @unlink($chunk);
        }

        $upload->forceFill([
            'upload_offset' => $upload->upload_offset + $size,
            'parts' => $upload->parts + 1,
        ])->save();

        if ($upload->upload_offset === $upload->upload_length) {
            $this->finalize($upload, $request);
        }
    }

    /**
     * DELETE /upload/resumable/{id}: termination.
     */
    public function destroy(Request $request, string $id): Response
    {
        $upload = $this->upload($request, $id);
        $this->discard($upload);

        return $this->tus(new Response('', 204));
    }

    /**
     * Assemble the parts, create the object, then drop the upload state
     * (also when the content is refused: the client must start over).
     */
    private function finalize(ResumableUpload $upload, Request $request): void
    {
        $assembled = tempnam(sys_get_temp_dir(), 'sl-storage-tus-');

        if ($assembled === false) {
            throw new RuntimeException('Unable to create the temporary assembly file');
        }

        try {
            $this->concatenate($upload, $assembled);
            $bucket = $this->store->bucket($upload->bucket_id);

            $this->store->store(
                $bucket,
                $upload->object_name,
                $assembled,
                $request->user(),
                $upload->upsert,
                isset($upload->metadata['cacheControl']) ? (string) $upload->metadata['cacheControl'] : null,
                isset($upload->metadata['contentType']) ? (string) $upload->metadata['contentType'] : null,
                is_array($upload->metadata['userMetadata'] ?? null) ? $upload->metadata['userMetadata'] : null,
            );
        } finally {
            @unlink($assembled);
            $this->discard($upload);
        }
    }

    private function concatenate(ResumableUpload $upload, string $target): void
    {
        $out = fopen($target, 'wb');

        if ($out === false) {
            throw new RuntimeException('Unable to open the temporary assembly file');
        }

        $disk = $this->store->disk();

        try {
            for ($index = 0; $index < $upload->parts; $index++) {
                $in = $disk->readStream($upload->partKey($index));

                if (! is_resource($in)) {
                    throw new RuntimeException("Part {$index} of upload {$upload->id} is missing");
                }

                try {
                    if (stream_copy_to_stream($in, $out) === false) {
                        throw new RuntimeException("Unable to copy part {$index}");
                    }
                } finally {
                    fclose($in);
                }
            }
        } finally {
            fclose($out);
        }
    }

    private function upload(Request $request, string $id): ResumableUpload
    {
        $upload = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? ResumableUpload::query()->find($id) : null;

        if (! $upload instanceof ResumableUpload || $upload->owner_id !== (string) $request->user()?->getAuthIdentifier()) {
            throw new StorageException(404, 'not_found', 'Upload not found', ['Tus-Resumable' => self::TUS_VERSION]);
        }

        if ($upload->isExpired()) {
            $this->discard($upload);

            throw new StorageException(410, 'expired', 'Upload expired', ['Tus-Resumable' => self::TUS_VERSION]);
        }

        return $upload;
    }

    private function discard(ResumableUpload $upload): void
    {
        try {
            $this->store->disk()->deleteDirectory($upload->partsDirectory());
        } catch (Throwable $e) {
            Log::warning('Resumable upload parts could not be deleted', ['upload' => $upload->id, 'exception' => $e]);
        }

        $upload->delete();

        // The upload is discarded on refused content (415...) and on expiry,
        // i.e. right before an error response that rolls the request
        // transaction back (rls middleware): drop the row again afterwards.
        $id = $upload->id;
        $upload->getConnection()->afterRollBack(fn () => ResumableUpload::query()->whereKey($id)->delete());
    }

    private function purgeExpired(string $ownerId): void
    {
        ResumableUpload::query()
            ->where('owner_id', $ownerId)
            ->where('expires_at', '<', now())
            ->get()
            ->each(fn (ResumableUpload $upload) => $this->discard($upload));
    }

    /**
     * Upload-Metadata: "key base64,key base64".
     *
     * @return array<string, string>
     */
    private function parseMetadata(string $header): array
    {
        $metadata = [];

        foreach (array_filter(array_map('trim', explode(',', $header))) as $pair) {
            $parts = explode(' ', $pair, 2);
            $value = isset($parts[1]) ? base64_decode($parts[1], true) : '';

            if ($value === false || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $parts[0]) !== 1) {
                throw StorageException::badRequest('Invalid Upload-Metadata header');
            }

            $metadata[$parts[0]] = $value;
        }

        return $metadata;
    }

    /**
     * What the finished object needs from Upload-Metadata: contentType,
     * cacheControl and the custom `metadata` (JSON).
     *
     * @param  array<string, string>  $metadata
     * @return array<string, mixed>
     */
    private function uploadMetadata(array $metadata): array
    {
        $kept = array_intersect_key($metadata, array_flip(['contentType', 'cacheControl']));
        $custom = IncomingContent::decodeMetadata($metadata['metadata'] ?? null);

        if ($custom !== null) {
            $kept['userMetadata'] = $custom;
        }

        return $kept;
    }

    private function assertTusVersion(Request $request): void
    {
        if ($request->headers->get('Tus-Resumable') !== self::TUS_VERSION) {
            throw new StorageException(412, 'unsupported_version', 'Tus-Resumable 1.0.0 is required', [
                'Tus-Version' => self::TUS_VERSION,
            ]);
        }
    }

    private function location(ResumableUpload $upload): string
    {
        return url(trim((string) config('supabase-storage.routes.prefix'), '/').'/upload/resumable/'.$upload->id);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function tus(Response $response, array $headers = []): Response
    {
        $response->headers->set('Tus-Resumable', self::TUS_VERSION);

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    private function release(Lock $lock): void
    {
        try {
            $lock->release();
        } catch (Throwable $e) {
            Log::warning('Resumable upload lock release failed', ['exception' => $e]);
        }
    }
}
