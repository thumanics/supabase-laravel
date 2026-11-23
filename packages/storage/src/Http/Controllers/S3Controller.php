<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use SupabaseLaravel\Storage\Contracts\DatabaseContext;
use SupabaseLaravel\Storage\Contracts\S3CredentialResolver;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Http\Middleware\ThrottleS3Requests;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\S3MultipartUpload;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\S3\BodyReader;
use SupabaseLaravel\Storage\S3\ObjectLister;
use SupabaseLaravel\Storage\S3\S3Exception;
use SupabaseLaravel\Storage\S3\ScopeAuthorizer;
use SupabaseLaravel\Storage\S3\SignatureV4;
use SupabaseLaravel\Storage\S3\SignedRequest;
use SupabaseLaravel\Storage\S3\Xml;
use SupabaseLaravel\Storage\Support\MimeSniffer;
use SupabaseLaravel\Storage\Support\ObjectStore;
use SupabaseLaravel\Storage\Support\PathGuard;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * S3 compatible endpoint: `{prefix}/s3`, path-style (`/{bucket}/{key}`),
 * AWS Signature Version 4 in the Authorization header or in a presigned
 * URL. For the S3 tools of a client (rclone, aws-cli, backup software).
 *
 * Who: an S3 access key (Contracts\S3CredentialResolver). It is no user:
 * the request runs as the service, WITHOUT the row policies of the
 * objects, but only inside the buckets of the key and read-only when the
 * key is (S3\ScopeAuthorizer). Every bucket a request names - the target,
 * the source of a copy, each key of a batch delete - goes through that
 * perimeter.
 *
 * What: every write goes through the object store of the package (same
 * disk, metadata, size limit of the bucket, real MIME type and its deny
 * list); nothing is written to the disk another way, except the parts of
 * a multipart upload, which wait under `s3-multipart/` until the store
 * writes the assembled object.
 *
 * Errors are S3 XML documents; an unexpected failure is reported and
 * answered as a bare InternalError (no message, path or disk key).
 */
class S3Controller extends Controller
{
    private const BUCKET_SUBRESOURCES = ['uploads', 'acl', 'versioning', 'versions', 'policy', 'cors', 'lifecycle', 'tagging', 'object-lock', 'encryption', 'website', 'notification', 'replication', 'logging'];

    private const OBJECT_SUBRESOURCES = ['acl', 'tagging', 'retention', 'legal-hold', 'attributes', 'torrent', 'restore', 'select'];

    private const MAX_XML_BYTES = 1024 * 1024;

    /** Longest object key of S3, in bytes. */
    private const MAX_KEY_BYTES = 1024;

    public function __construct(
        private readonly S3CredentialResolver $credentials,
        private readonly DatabaseContext $context,
        private readonly MimeSniffer $sniffer,
    ) {}

    public function __invoke(Request $request): SymfonyResponse
    {
        $requestId = strtoupper(bin2hex(random_bytes(8)));
        $uri = $request->server('REQUEST_URI');
        [$rawPath, $rawQuery] = array_pad(explode('?', is_string($uri) && $uri !== '' ? $uri : $request->getRequestUri(), 2), 2, '');
        $method = $request->getRealMethod();
        $resource = '/';

        try {
            [$bucketId, $key] = $this->target($rawPath);
            $resource = '/'.$bucketId.($key === '' ? '' : '/'.$key);

            $signed = $this->verifier()->verify($method, $rawPath, $rawQuery, $this->headers($request), fn (string $id) => $this->credentials->resolve($id), Carbon::now());
            $request->attributes->set(ThrottleS3Requests::ATTRIBUTE, $signed->credential->accessKeyId);
            $this->credentials->used($signed->credential);

            $query = [];
            foreach (SignatureV4::parseQuery($rawQuery) as [$name, $value]) {
                $query[$name] ??= $value;
            }

            $response = $this->context->asService(fn (): SymfonyResponse => $this->dispatch($request, $method, $signed, $bucketId, $key, $query));
        } catch (S3Exception $exception) {
            $response = Xml::error($exception, $resource, $requestId);
        } catch (StorageException $exception) {
            $response = Xml::error(S3Exception::fromStorage($exception), $resource, $requestId);
        } catch (Throwable $exception) {
            report($exception);
            $response = Xml::error(new S3Exception('InternalError', 'We encountered an internal error. Please try again.', 500), $resource, $requestId);
        }

        $response->headers->set('x-amz-request-id', $requestId);

        if ($method === 'HEAD' && ! $response instanceof StreamedResponse) {
            $response->setContent('');
        }

        return $response;
    }

    /**
     * @param  array<string, string>  $query
     */
    private function dispatch(Request $request, string $method, SignedRequest $signed, string $bucketId, string $key, array $query): SymfonyResponse
    {
        $store = new ObjectStore(new ScopeAuthorizer($signed->credential), $this->sniffer, $this->context);

        if ($bucketId === '') {
            return $method === 'GET' ? $this->listBuckets($signed) : throw S3Exception::methodNotAllowed();
        }

        if ($key === '') {
            if (array_intersect(array_keys($query), self::BUCKET_SUBRESOURCES) !== []) {
                throw S3Exception::notImplemented();
            }

            return match ($method) {
                'GET' => array_key_exists('location', $query)
                    ? $this->bucketLocation($store, $signed, $bucketId)
                    : $this->listObjects($store, $signed, $bucketId, $query),
                'HEAD' => $this->headBucket($store, $signed, $bucketId),
                'POST' => array_key_exists('delete', $query) ? $this->deleteObjects($request, $store, $signed, $bucketId) : throw S3Exception::methodNotAllowed(),
                // Buckets are created and removed in the studio, never by a key.
                'PUT', 'DELETE' => throw S3Exception::accessDenied('Buckets are managed by an administrator.'),
                default => throw S3Exception::methodNotAllowed(),
            };
        }

        if (array_intersect(array_keys($query), self::OBJECT_SUBRESOURCES) !== []) {
            throw S3Exception::notImplemented();
        }

        $uploadId = $query['uploadId'] ?? null;

        return match ($method) {
            'GET', 'HEAD' => $uploadId !== null && $method === 'GET'
                ? $this->listParts($store, $signed, $bucketId, $key, $uploadId)
                : $this->getObject($request, $store, $signed, $bucketId, $key),
            'PUT' => match (true) {
                $uploadId !== null && $request->headers->has('x-amz-copy-source') => throw S3Exception::notImplemented(),
                $uploadId !== null => $this->uploadPart($request, $store, $signed, $bucketId, $key, $uploadId, $query['partNumber'] ?? ''),
                $request->headers->has('x-amz-copy-source') => $this->copyObject($request, $store, $signed, $bucketId, $key),
                default => $this->putObject($request, $store, $signed, $bucketId, $key),
            },
            'POST' => match (true) {
                array_key_exists('uploads', $query) => $this->createMultipartUpload($request, $store, $signed, $bucketId, $key),
                $uploadId !== null => $this->completeMultipartUpload($request, $store, $signed, $bucketId, $key, $uploadId),
                default => throw S3Exception::methodNotAllowed(),
            },
            'DELETE' => $uploadId !== null
                ? $this->abortMultipartUpload($store, $signed, $bucketId, $key, $uploadId)
                : $this->deleteObject($store, $signed, $bucketId, $key),
            default => throw S3Exception::methodNotAllowed(),
        };
    }

    // ---- Buckets ------------------------------------------------------------

    private function listBuckets(SignedRequest $signed): Response
    {
        $buckets = $signed->credential->buckets === []
            ? []
            : Bucket::query()->whereIn('id', $signed->credential->buckets)->orderBy('id')->get()
                ->map(static fn (Bucket $bucket): array => ['Name' => $bucket->id, 'CreationDate' => self::date($bucket->created_at)])
                ->all();

        return Xml::response('ListAllMyBucketsResult', [
            'Owner' => ['ID' => $signed->credential->accessKeyId, 'DisplayName' => $signed->credential->accessKeyId],
            'Buckets' => ['Bucket' => array_values($buckets)],
        ]);
    }

    private function headBucket(ObjectStore $store, SignedRequest $signed, string $bucketId): Response
    {
        $this->bucket($store, $signed, $bucketId);

        return new Response('', 200, ['x-amz-bucket-region' => $this->region()]);
    }

    private function bucketLocation(ObjectStore $store, SignedRequest $signed, string $bucketId): Response
    {
        $this->bucket($store, $signed, $bucketId);
        $body = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<LocationConstraint xmlns="'.Xml::NAMESPACE.'">'.htmlspecialchars($this->region(), ENT_XML1).'</LocationConstraint>';

        return new Response($body, 200, ['Content-Type' => 'application/xml']);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function listObjects(ObjectStore $store, SignedRequest $signed, string $bucketId, array $query): Response
    {
        $bucket = $this->bucket($store, $signed, $bucketId);
        $v2 = ($query['list-type'] ?? '') === '2';
        $prefix = $query['prefix'] ?? '';
        $delimiter = $query['delimiter'] ?? '';
        $maxKeys = $query['max-keys'] ?? '1000';

        if (! ctype_digit($maxKeys)) {
            throw S3Exception::invalidArgument('max-keys must be a non-negative integer.');
        }

        $maxKeys = min((int) $maxKeys, (int) config('supabase-storage.list_max_limit', 1000));
        $encode = ($query['encoding-type'] ?? '') === 'url'
            ? static fn (string $value): string => str_replace('%2F', '/', rawurlencode($value))
            : static fn (string $value): string => $value;

        if ($v2) {
            $token = $query['continuation-token'] ?? null;
            $after = $token !== null ? base64_decode(strtr($token, '-_', '+/'), true) : ($query['start-after'] ?? '');

            if ($after === false) {
                throw S3Exception::invalidArgument('The continuation token provided is incorrect.');
            }
        } else {
            $after = $query['marker'] ?? '';
        }

        $page = (new ObjectLister(max(1, (int) config('supabase-storage.s3.list_max_prefixes', 100))))->list($bucket, $prefix, $delimiter, $after, $maxKeys);

        $contents = array_map(static fn (StorageObject $object): array => [
            'Key' => $encode($object->name),
            'LastModified' => self::date($object->updated_at),
            'ETag' => $object->eTag(),
            'Size' => $object->size(),
            'StorageClass' => 'STANDARD',
        ], $page['objects']);
        $prefixes = array_map(static fn (string $common): array => ['Prefix' => $encode($common)], $page['prefixes']);

        $head = [
            'Name' => $bucket->id,
            'Prefix' => $encode($prefix),
            'Delimiter' => $delimiter === '' ? null : $encode($delimiter),
            'MaxKeys' => $maxKeys,
            'EncodingType' => ($query['encoding-type'] ?? '') === 'url' ? 'url' : null,
            'IsTruncated' => $page['truncated'],
        ];

        if ($v2) {
            $head += [
                'KeyCount' => count($contents) + count($prefixes),
                'ContinuationToken' => $query['continuation-token'] ?? null,
                'NextContinuationToken' => $page['truncated'] ? rtrim(strtr(base64_encode($page['next']), '+/', '-_'), '=') : null,
                'StartAfter' => isset($query['start-after']) ? $encode($query['start-after']) : null,
            ];
        } else {
            $head += ['Marker' => $encode($query['marker'] ?? ''), 'NextMarker' => $page['truncated'] ? $encode($page['next']) : null];
        }

        return Xml::response('ListBucketResult', $head + ['Contents' => $contents, 'CommonPrefixes' => $prefixes]);
    }

    // ---- Objects ------------------------------------------------------------

    private function getObject(Request $request, ObjectStore $store, SignedRequest $signed, string $bucketId, string $key): SymfonyResponse
    {
        $object = $this->object($store, $this->bucket($store, $signed, $bucketId), $key);
        $size = $object->size();
        $headers = [
            'Content-Type' => $object->mimeType(),
            'ETag' => $object->eTag(),
            'Last-Modified' => ($object->updated_at ?? Carbon::now())->toRfc7231String(),
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => $object->cacheControl(),
            'X-Content-Type-Options' => 'nosniff',
        ];

        // As Support\ObjectResponder: an object opened in a browser (presigned
        // URL) is named, never sniffed and never runs a script.
        $fileName = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\]/', '_', basename($key));
        $fallback = (string) preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', $fileName);
        $headers['Content-Disposition'] = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $fileName === '' ? 'file' : $fileName, $fallback === '' ? 'file' : $fallback);

        if ($object->mimeType() !== 'application/pdf') {
            $headers['Content-Security-Policy'] = "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox";
        }

        foreach ((array) $object->user_metadata as $name => $value) {
            if (is_scalar($value) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', (string) $name) === 1) {
                $headers['x-amz-meta-'.strtolower((string) $name)] = (string) preg_replace('/[^\x20-\x7E]/', '?', (string) $value);
            }
        }

        $ifNoneMatch = $request->headers->get('If-None-Match');

        if ($ifNoneMatch !== null && in_array($object->eTag(), array_map('trim', explode(',', $ifNoneMatch)), true)) {
            return new Response('', 304, ['ETag' => $object->eTag()]);
        }

        $start = 0;
        $length = $size;
        $status = 200;
        $range = $request->headers->get('Range');

        if ($range !== null && $size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $matches) === 1 && ($matches[1] !== '' || $matches[2] !== '')) {
            if ($matches[1] === '') {
                $start = max(0, $size - (int) $matches[2]);
                $end = $size - 1;
            } else {
                $start = (int) $matches[1];
                $end = $matches[2] === '' ? $size - 1 : min((int) $matches[2], $size - 1);
            }

            if ($start >= $size || $start > $end || ($matches[1] === '' && (int) $matches[2] === 0)) {
                throw S3Exception::invalidRange();
            }

            $length = $end - $start + 1;
            $status = 206;
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        $headers['Content-Length'] = (string) $length;

        if ($request->getRealMethod() === 'HEAD') {
            return new Response('', $status, $headers);
        }

        $disk = $store->disk();
        $diskKey = $object->diskKey();

        return new StreamedResponse(static function () use ($disk, $diskKey, $start, $length): void {
            $stream = $disk->readStream($diskKey);

            if (! is_resource($stream)) {
                return;
            }

            try {
                if ($start > 0 && (! stream_get_meta_data($stream)['seekable'] || fseek($stream, $start) !== 0)) {
                    for ($skip = $start; $skip > 0 && ! feof($stream);) {
                        $skip -= strlen((string) fread($stream, min(65536, $skip)));
                    }
                }

                for ($left = $length; $left > 0 && ! feof($stream);) {
                    $buffer = fread($stream, min(65536, $left));

                    if ($buffer === false || $buffer === '') {
                        break;
                    }

                    $left -= strlen($buffer);
                    echo $buffer;
                }
            } finally {
                fclose($stream);
            }
        }, $status, $headers);
    }

    private function putObject(Request $request, ObjectStore $store, SignedRequest $signed, string $bucketId, string $key): Response
    {
        $bucket = $this->writableBucket($store, $signed, $bucketId);
        PathGuard::objectName($key);
        $store->assertCanWrite($bucket, $key, null, true);

        $path = BodyReader::toTemporaryFile($request->getContent(true), $signed, $bucket->effectiveSizeLimit());

        try {
            $this->assertContentMd5($request, $path);
            $object = $store->store($bucket, $key, $path, null, true, $request->headers->get('Cache-Control'), $request->headers->get('Content-Type'), $this->userMetadata($request));
        } finally {
            @unlink($path);
        }

        return new Response('', 200, ['ETag' => $object->eTag()]);
    }

    private function copyObject(Request $request, ObjectStore $store, SignedRequest $signed, string $bucketId, string $key): Response
    {
        $bucket = $this->writableBucket($store, $signed, $bucketId);
        $source = explode('?', rawurldecode((string) $request->headers->get('x-amz-copy-source')), 2)[0];
        [$sourceBucket, $sourceKey] = array_pad(explode('/', ltrim($source, '/'), 2), 2, '');

        if ($sourceBucket === '' || $sourceKey === '') {
            throw S3Exception::invalidArgument('x-amz-copy-source must be bucket/key.');
        }

        // The source bucket is inside the perimeter of the key too.
        $from = $this->object($store, $this->bucket($store, $signed, $sourceBucket), $sourceKey);
        $copy = $store->copy($from, $bucket, $key, null, true);

        return Xml::response('CopyObjectResult', ['LastModified' => self::date($copy->updated_at), 'ETag' => $copy->eTag()]);
    }

    private function deleteObject(ObjectStore $store, SignedRequest $signed, string $bucketId, string $key): Response
    {
        $bucket = $this->writableBucket($store, $signed, $bucketId);

        try {
            $object = $store->find($bucket, $key);
        } catch (StorageException) {
            $object = null;
        }

        if ($object !== null) {
            $store->delete(collect([$object]));
        }

        return new Response('', 204);
    }

    private function deleteObjects(Request $request, ObjectStore $store, SignedRequest $signed, string $bucketId): Response
    {
        $bucket = $this->writableBucket($store, $signed, $bucketId);
        $xml = Xml::parse($this->body($request, $signed, self::MAX_XML_BYTES));
        $entries = Xml::children($xml, 'Object');

        if ($entries === [] || count($entries) > 1000) {
            throw S3Exception::malformedXml();
        }

        $quiet = strtolower((string) Xml::text($xml, 'Quiet')) === 'true';
        $deleted = [];
        $errors = [];

        // Read once, bounded: no key of the document is longer than S3 allows.
        $keys = [];

        foreach ($entries as $entry) {
            $key = (string) Xml::text($entry, 'Key');

            if (strlen($key) > self::MAX_KEY_BYTES) {
                throw S3Exception::malformedXml();
            }

            $keys[] = $key;
        }

        foreach ($keys as $key) {
            try {
                $object = $store->find($bucket, $key);

                if ($object !== null) {
                    $store->delete(collect([$object]));
                }

                $deleted[] = ['Key' => $key];
            } catch (StorageException $exception) {
                $error = S3Exception::fromStorage($exception);
                $errors[] = ['Key' => $key, 'Code' => $error->s3Code, 'Message' => $error->getMessage()];
            }
        }

        return Xml::response('DeleteResult', ['Deleted' => $quiet ? [] : $deleted, 'Error' => $errors]);
    }

    // ---- Multipart uploads --------------------------------------------------

    private function createMultipartUpload(Request $request, ObjectStore $store, SignedRequest $signed, string $bucketId, string $key): Response
    {
        $bucket = $this->writableBucket($store, $signed, $bucketId);
        PathGuard::objectName($key);
        $store->assertCanWrite($bucket, $key, null, true);

        $pending = S3MultipartUpload::query()
            ->where('access_key_id', $signed->credential->accessKeyId)
            ->where('created_at', '>=', $this->multipartFloor())
            ->count();

        if ($pending >= max(1, (int) config('supabase-storage.s3.multipart.max_pending', 20))) {
            throw new S3Exception('SlowDown', 'Too many multipart uploads are in progress for this access key.', 503);
        }

        $upload = S3MultipartUpload::query()->create([
            'bucket_id' => $bucket->id,
            'name' => $key,
            'access_key_id' => $signed->credential->accessKeyId,
            'content_type' => $request->headers->get('Content-Type'),
            'cache_control' => $request->headers->get('Cache-Control'),
            'user_metadata' => $this->userMetadata($request),
            'parts' => [],
        ]);

        return Xml::response('InitiateMultipartUploadResult', ['Bucket' => $bucket->id, 'Key' => $key, 'UploadId' => $upload->id]);
    }

    private function uploadPart(Request $request, ObjectStore $store, SignedRequest $signed, string $bucketId, string $key, string $uploadId, string $partNumber): Response
    {
        $bucket = $this->writableBucket($store, $signed, $bucketId);
        $upload = $this->upload($signed, $bucket, $key, $uploadId);

        if (! ctype_digit($partNumber) || (int) $partNumber < 1 || (int) $partNumber > 10000) {
            throw S3Exception::invalidArgument('Part number must be an integer between 1 and 10000, inclusive.');
        }

        $number = (int) $partNumber;
        $limit = $bucket->effectiveSizeLimit();
        $path = BodyReader::toTemporaryFile($request->getContent(true), $signed, $limit);

        try {
            $this->assertContentMd5($request, $path);
            $size = (int) filesize($path);
            $eTag = '"'.md5_file($path).'"';

            DB::transaction(function () use ($store, $upload, $number, $size, $eTag, $limit, $path): void {
                /** @var S3MultipartUpload $locked */
                $locked = S3MultipartUpload::query()->whereKey($upload->id)->lockForUpdate()->firstOrFail();
                $parts = $locked->partList();
                unset($parts[$number]);

                // The parts together may never weigh more than the bucket accepts.
                if (array_sum(array_column($parts, 'size')) + $size > $limit) {
                    throw S3Exception::entityTooLarge();
                }

                $store->writeFile($path, $locked->partKey($number));
                $parts[$number] = ['etag' => $eTag, 'size' => $size, 'at' => Carbon::now()->toIso8601ZuluString('millisecond')];
                $locked->forceFill(['parts' => $parts])->save();
            });
        } finally {
            @unlink($path);
        }

        return new Response('', 200, ['ETag' => $eTag]);
    }

    private function completeMultipartUpload(Request $request, ObjectStore $store, SignedRequest $signed, string $bucketId, string $key, string $uploadId): Response
    {
        if (strlen($key) > self::MAX_KEY_BYTES) {
            throw new S3Exception('KeyTooLongError', 'Your key is too long.', 400);
        }

        $bucket = $this->writableBucket($store, $signed, $bucketId);
        $upload = $this->upload($signed, $bucket, $key, $uploadId);
        $stored = $upload->partList();
        $previous = 0;
        $numbers = [];

        foreach (Xml::children(Xml::parse($this->body($request, $signed, self::MAX_XML_BYTES)), 'Part') as $part) {
            $number = (int) Xml::text($part, 'PartNumber');
            $eTag = trim((string) Xml::text($part, 'ETag'), '"');

            if ($number <= $previous) {
                throw new S3Exception('InvalidPartOrder', 'The list of parts was not in ascending order.', 400);
            }

            if (! isset($stored[$number]) || ! hash_equals(trim($stored[$number]['etag'], '"'), $eTag)) {
                throw new S3Exception('InvalidPart', 'One or more of the specified parts could not be found.', 400);
            }

            $previous = $number;
            $numbers[] = $number;
        }

        if ($numbers === []) {
            throw S3Exception::malformedXml();
        }

        $path = $this->assemble($store, $upload, $numbers);

        try {
            // Size, real MIME type and write: the object store, as any upload.
            $object = $store->store($bucket, $key, $path, null, true, $upload->cache_control, $upload->content_type, $upload->user_metadata);
        } finally {
            @unlink($path);
        }

        $this->forget($store, $upload);

        return Xml::response('CompleteMultipartUploadResult', [
            'Location' => $request->getSchemeAndHttpHost().'/'.trim((string) config('supabase-storage.routes.prefix'), '/').'/s3/'.$bucket->id.'/'.implode('/', array_map('rawurlencode', explode('/', $key))),
            'Bucket' => $bucket->id,
            'Key' => $key,
            'ETag' => $object->eTag(),
        ]);
    }

    /**
     * The parts, in order, in one local temporary file.
     *
     * @param  list<int>  $numbers
     */
    private function assemble(ObjectStore $store, S3MultipartUpload $upload, array $numbers): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sl-s3-');
        $out = $path === false ? false : fopen($path, 'wb');

        if ($path === false || $out === false) {
            throw new RuntimeException('Unable to create a temporary file');
        }

        try {
            foreach ($numbers as $number) {
                $in = $store->disk()->readStream($upload->partKey($number));

                if (! is_resource($in)) {
                    throw new S3Exception('InvalidPart', 'One or more of the specified parts could not be found.', 400);
                }

                try {
                    stream_copy_to_stream($in, $out);
                } finally {
                    fclose($in);
                }
            }
        } catch (Throwable $exception) {
            fclose($out);
            @unlink($path);

            throw $exception;
        }

        fclose($out);

        return $path;
    }

    private function abortMultipartUpload(ObjectStore $store, SignedRequest $signed, string $bucketId, string $key, string $uploadId): Response
    {
        $bucket = $this->writableBucket($store, $signed, $bucketId);
        $this->forget($store, $this->upload($signed, $bucket, $key, $uploadId));

        return new Response('', 204);
    }

    private function listParts(ObjectStore $store, SignedRequest $signed, string $bucketId, string $key, string $uploadId): Response
    {
        $bucket = $this->bucket($store, $signed, $bucketId);
        $upload = $this->upload($signed, $bucket, $key, $uploadId);
        $parts = [];

        foreach ($upload->partList() as $number => $part) {
            $parts[] = ['PartNumber' => $number, 'LastModified' => $part['at'], 'ETag' => $part['etag'], 'Size' => $part['size']];
        }

        return Xml::response('ListPartsResult', [
            'Bucket' => $bucket->id,
            'Key' => $key,
            'UploadId' => $upload->id,
            'StorageClass' => 'STANDARD',
            'IsTruncated' => false,
            'Part' => $parts,
        ]);
    }

    /**
     * An upload id only opens the upload of the SAME access key, bucket and
     * object name, and only while it has not expired.
     */
    private function upload(SignedRequest $signed, Bucket $bucket, string $key, string $uploadId): S3MultipartUpload
    {
        $upload = Str::isUuid($uploadId)
            ? S3MultipartUpload::query()
                ->whereKey($uploadId)
                ->where('bucket_id', $bucket->id)
                ->where('name', $key)
                ->where('access_key_id', $signed->credential->accessKeyId)
                ->where('created_at', '>=', $this->multipartFloor())
                ->first()
            : null;

        return $upload instanceof S3MultipartUpload ? $upload : throw S3Exception::noSuchUpload();
    }

    private function forget(ObjectStore $store, S3MultipartUpload $upload): void
    {
        $directory = $upload->partsDirectory();
        $upload->delete();

        try {
            $store->disk()->deleteDirectory($directory);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function multipartFloor(): Carbon
    {
        return Carbon::now()->subHours(max(1, (int) config('supabase-storage.s3.multipart.ttl_hours', 24)));
    }

    // ---- Helpers ------------------------------------------------------------

    /**
     * The bucket, inside the perimeter of the key. A bucket outside of it
     * answers AccessDenied whether it exists or not.
     */
    private function bucket(ObjectStore $store, SignedRequest $signed, string $bucketId): Bucket
    {
        if (! $signed->credential->reaches($bucketId)) {
            throw S3Exception::accessDenied();
        }

        try {
            return $store->bucket($bucketId);
        } catch (StorageException) {
            throw S3Exception::noSuchBucket();
        }
    }

    private function writableBucket(ObjectStore $store, SignedRequest $signed, string $bucketId): Bucket
    {
        $bucket = $this->bucket($store, $signed, $bucketId);

        if ($signed->credential->readOnly) {
            throw S3Exception::accessDenied('This access key is read-only.');
        }

        return $bucket;
    }

    private function object(ObjectStore $store, Bucket $bucket, string $key): StorageObject
    {
        try {
            return $store->readable($bucket, $key, null);
        } catch (StorageException) {
            throw S3Exception::noSuchKey();
        }
    }

    private function body(Request $request, SignedRequest $signed, int $maxBytes): string
    {
        $path = BodyReader::toTemporaryFile($request->getContent(true), $signed, $maxBytes);

        try {
            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private function assertContentMd5(Request $request, string $path): void
    {
        $given = $request->headers->get('Content-MD5');

        if ($given !== null && ! hash_equals(base64_encode((string) md5_file($path, true)), $given)) {
            throw new S3Exception('BadDigest', 'The Content-MD5 you specified did not match what we received.', 400);
        }
    }

    /**
     * @return array<string, string>|null
     */
    private function userMetadata(Request $request): ?array
    {
        $metadata = [];
        $bytes = 0;

        foreach ($request->headers->all() as $name => $values) {
            if (str_starts_with((string) $name, 'x-amz-meta-') && strlen((string) $name) > 11) {
                $value = (string) ($values[0] ?? '');
                $bytes += strlen((string) $name) + strlen($value);
                $metadata[substr((string) $name, 11)] = $value;
            }
        }

        if ($bytes > 2048) {
            throw new S3Exception('MetadataTooLarge', 'Your metadata headers exceed the maximum allowed metadata size.', 400);
        }

        return $metadata === [] ? null : $metadata;
    }

    /**
     * `/{bucket}/{key}` after the endpoint, decoded.
     *
     * @return array{0: string, 1: string}
     */
    private function target(string $rawPath): array
    {
        $endpoint = '/'.trim((string) config('supabase-storage.routes.prefix'), '/').'/s3';
        $position = strpos($rawPath, $endpoint);
        $rest = $position === false ? '' : ltrim(substr($rawPath, $position + strlen($endpoint)), '/');
        [$bucket, $key] = array_pad(explode('/', $rest, 2), 2, '');

        return [rawurldecode($bucket), rawurldecode($key)];
    }

    /**
     * @return array<string, string>
     */
    private function headers(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = implode(',', array_map(static fn (?string $value): string => (string) $value, $values));
        }

        return $headers;
    }

    private function verifier(): SignatureV4
    {
        return new SignatureV4(
            $this->region(),
            max(0, (int) config('supabase-storage.s3.clock_skew', 900)),
            max(1, (int) config('supabase-storage.s3.presigned_max_ttl', 604800)),
        );
    }

    private function region(): string
    {
        return (string) config('supabase-storage.s3.region', 'us-east-1');
    }

    private static function date(?Carbon $date): string
    {
        return ($date ?? Carbon::now())->toIso8601ZuluString('millisecond');
    }
}
