<?php

namespace SupabaseLaravel\Storage\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;
use Throwable;

/**
 * Writes, copies, moves and deletes objects: database row + bytes on the
 * Flysystem disk, with size / real MIME checks and authorization.
 *
 * Write order: new bytes are written under a fresh version key first, the row
 * is then inserted or switched to that version inside a transaction (row lock
 * on overwrite), and the previous version is removed after commit. A failure
 * at any step leaves the previous object intact.
 */
class ObjectStore
{
    public function __construct(
        private readonly StorageAuthorizer $authorizer,
        private readonly MimeSniffer $sniffer,
    ) {}

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('supabase-storage.disk'));
    }

    public function authorizer(): StorageAuthorizer
    {
        return $this->authorizer;
    }

    public function bucket(string $bucketId): Bucket
    {
        $bucket = Bucket::query()->find(PathGuard::bucketId($bucketId));

        if (! $bucket instanceof Bucket) {
            throw StorageException::bucketNotFound();
        }

        return $bucket;
    }

    /**
     * Bucket the user may see (a hidden bucket answers 404, like a missing one).
     */
    public function visibleBucket(string $bucketId, ?Authenticatable $user): Bucket
    {
        $bucket = $this->bucket($bucketId);

        if (! $this->authorizer->canViewBucket($user, $bucket) && ! $this->authorizer->canManageBuckets($user)) {
            throw StorageException::bucketNotFound();
        }

        return $bucket;
    }

    public function find(Bucket $bucket, string $name): ?StorageObject
    {
        $object = StorageObject::query()
            ->where('bucket_id', $bucket->id)
            ->where('name', PathGuard::objectName($name))
            ->first();

        $object?->setRelation('bucket', $bucket);

        return $object;
    }

    /**
     * Object the user may read. Unreadable objects answer 404 so that their
     * existence is not disclosed.
     */
    public function readable(Bucket $bucket, string $name, ?Authenticatable $user): StorageObject
    {
        $object = $this->find($bucket, $name);

        if ($object === null || ! $this->authorizer->canReadObject($user, $object)) {
            throw StorageException::objectNotFound();
        }

        return $object;
    }

    /**
     * Check a write before any byte is accepted (no disk I/O for intruders).
     */
    public function assertCanWrite(Bucket $bucket, string $name, ?Authenticatable $user, bool $upsert, bool $mustExist = false): ?StorageObject
    {
        $existing = $this->find($bucket, $name);

        if ($existing === null) {
            if ($mustExist) {
                throw StorageException::objectNotFound();
            }

            if (! $this->authorizer->canCreateObject($user, $bucket, $name)) {
                throw StorageException::forbidden('new row violates the storage policy');
            }

            return null;
        }

        if (! $upsert) {
            throw StorageException::duplicate();
        }

        if (! $this->authorizer->canUpdateObject($user, $existing)) {
            throw StorageException::forbidden('You are not allowed to overwrite this object');
        }

        return $existing;
    }

    /**
     * Store the local file as `$name` in `$bucket`.
     *
     * @param  array<string, mixed>|null  $userMetadata
     */
    public function store(
        Bucket $bucket,
        string $name,
        string $localPath,
        ?Authenticatable $user,
        bool $upsert = false,
        ?string $cacheControl = null,
        ?string $declaredMimeType = null,
        ?array $userMetadata = null,
        bool $mustExist = false,
    ): StorageObject {
        PathGuard::objectName($name);
        $this->assertCanWrite($bucket, $name, $user, $upsert, $mustExist);

        $metadata = $this->describe($bucket, $localPath, $cacheControl, $declaredMimeType);
        $version = (string) Str::uuid();
        $this->writeFile($localPath, StorageObject::diskKeyFor($version));

        return $this->commitVersion($bucket, $name, $version, $metadata, $user, $upsert, $mustExist, $userMetadata);
    }

    /**
     * Size and MIME checks of a local file against the bucket rules.
     *
     * @return array<string, mixed>
     */
    public function describe(Bucket $bucket, string $localPath, ?string $cacheControl = null, ?string $declaredMimeType = null): array
    {
        clearstatcache(true, $localPath);
        $size = (int) @filesize($localPath);

        if ($size > $bucket->effectiveSizeLimit()) {
            throw StorageException::payloadTooLarge();
        }

        $sniffed = $this->sniffer->sniff($localPath) ?? 'application/octet-stream';
        $mimeType = $this->resolveMimeType($sniffed, $declaredMimeType);

        if ($this->sniffer->isDenied($sniffed) || $this->sniffer->isDenied($mimeType)) {
            throw StorageException::invalidMimeType($sniffed);
        }

        if (! $bucket->acceptsMimeType($mimeType)) {
            throw StorageException::invalidMimeType($mimeType);
        }

        return [
            'eTag' => '"'.md5_file($localPath).'"',
            'size' => $size,
            'mimetype' => $mimeType,
            'cacheControl' => $this->normaliseCacheControl($cacheControl),
            'lastModified' => now()->toIso8601ZuluString('millisecond'),
            'contentLength' => $size,
            'httpStatusCode' => 200,
        ];
    }

    /**
     * Copy `$source` to `$destinationBucket/$destinationName` (new owner: $user).
     */
    public function copy(StorageObject $source, Bucket $destinationBucket, string $destinationName, ?Authenticatable $user, bool $upsert = false): StorageObject
    {
        PathGuard::objectName($destinationName);
        $this->assertCanWrite($destinationBucket, $destinationName, $user, $upsert);
        $this->assertFitsBucket($source, $destinationBucket);

        $version = (string) Str::uuid();
        $this->disk()->copy($source->diskKey(), StorageObject::diskKeyFor($version));

        $metadata = array_merge((array) $source->metadata, [
            'lastModified' => now()->toIso8601ZuluString('millisecond'),
        ]);

        return $this->commitVersion($destinationBucket, $destinationName, $version, $metadata, $user, $upsert, false, $source->user_metadata);
    }

    /**
     * Rename / move: a database update only (disk keys do not depend on names).
     */
    public function move(StorageObject $source, Bucket $destinationBucket, string $destinationName, ?Authenticatable $user): StorageObject
    {
        PathGuard::objectName($destinationName);

        if (! $this->authorizer->canUpdateObject($user, $source) || ! $this->authorizer->canDeleteObject($user, $source)) {
            throw StorageException::forbidden('You are not allowed to move this object');
        }

        $this->assertCanWrite($destinationBucket, $destinationName, $user, false);
        $this->assertFitsBucket($source, $destinationBucket);

        try {
            $source->forceFill([
                'bucket_id' => $destinationBucket->id,
                'name' => $destinationName,
            ])->save();
        } catch (QueryException $e) {
            throw $this->isUniqueViolation($e) ? StorageException::duplicate() : $e;
        }

        return $source->setRelation('bucket', $destinationBucket);
    }

    /**
     * Delete the given objects (rows first, then bytes).
     *
     * @param  Collection<int, StorageObject>  $objects
     */
    public function delete(Collection $objects): void
    {
        if ($objects->isEmpty()) {
            return;
        }

        StorageObject::query()->whereIn('id', $objects->pluck('id')->all())->delete();

        foreach ($objects as $object) {
            $this->deleteKey($object->diskKey());
        }
    }

    /**
     * Copy a local file onto the disk through streams (no full read in memory).
     */
    public function writeFile(string $localPath, string $key): void
    {
        $in = @fopen($localPath, 'rb');

        if ($in === false) {
            throw new RuntimeException('Unable to open the uploaded content');
        }

        try {
            $written = $this->disk()->writeStream($key, $in);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }

        if ($written === false) {
            throw new RuntimeException("Unable to write '{$key}' on the storage disk");
        }
    }

    public function deleteKey(string $key): void
    {
        try {
            $this->disk()->delete($key);
        } catch (Throwable $e) {
            Log::warning('Storage object bytes could not be deleted', ['key' => $key, 'exception' => $e]);
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>|null  $userMetadata
     */
    private function commitVersion(
        Bucket $bucket,
        string $name,
        string $version,
        array $metadata,
        ?Authenticatable $user,
        bool $upsert,
        bool $mustExist,
        ?array $userMetadata,
    ): StorageObject {
        $previousVersion = null;

        try {
            $object = DB::transaction(function () use ($bucket, $name, $version, $metadata, $user, $upsert, $mustExist, $userMetadata, &$previousVersion): StorageObject {
                $existing = StorageObject::query()
                    ->where('bucket_id', $bucket->id)
                    ->where('name', $name)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $existing->setRelation('bucket', $bucket);

                    if (! $upsert) {
                        throw StorageException::duplicate();
                    }

                    if (! $this->authorizer->canUpdateObject($user, $existing)) {
                        throw StorageException::forbidden('You are not allowed to overwrite this object');
                    }

                    $previousVersion = $existing->version;
                    $existing->forceFill([
                        'version' => $version,
                        'metadata' => $metadata,
                        'user_metadata' => $userMetadata ?? $existing->user_metadata,
                    ])->save();

                    return $existing;
                }

                if ($mustExist) {
                    throw StorageException::objectNotFound();
                }

                $object = new StorageObject;
                $object->forceFill([
                    'bucket_id' => $bucket->id,
                    'name' => $name,
                    'owner_id' => $user !== null ? (string) $user->getAuthIdentifier() : null,
                    'version' => $version,
                    'metadata' => $metadata,
                    'user_metadata' => $userMetadata,
                ])->save();

                return $object->setRelation('bucket', $bucket);
            });
        } catch (Throwable $e) {
            $this->deleteKey(StorageObject::diskKeyFor($version));

            if ($e instanceof QueryException && $this->isUniqueViolation($e)) {
                throw StorageException::duplicate();
            }

            throw $e;
        }

        if ($previousVersion !== null) {
            $this->deleteKey(StorageObject::diskKeyFor($previousVersion));
        }

        return $object;
    }

    private function assertFitsBucket(StorageObject $object, Bucket $bucket): void
    {
        if ($object->size() > $bucket->effectiveSizeLimit()) {
            throw StorageException::payloadTooLarge();
        }

        if (! $bucket->acceptsMimeType($object->mimeType())) {
            throw StorageException::invalidMimeType($object->mimeType());
        }
    }

    /**
     * The sniffed type wins. A declared text subtype (text/csv, text/markdown)
     * refines a generic text/plain sniff, nothing else.
     */
    private function resolveMimeType(string $sniffed, ?string $declared): string
    {
        $declared = strtolower(trim(explode(';', (string) $declared)[0]));

        if ($sniffed === 'text/plain'
            && str_starts_with($declared, 'text/')
            && preg_match('#^text/[a-z0-9.+-]+$#', $declared) === 1
            && ! $this->sniffer->isDenied($declared)) {
            return $declared;
        }

        return $sniffed;
    }

    private function normaliseCacheControl(?string $cacheControl): string
    {
        $cacheControl = trim((string) $cacheControl);

        if ($cacheControl !== '' && ctype_digit($cacheControl)) {
            return 'max-age='.min((int) $cacheControl, 31_536_000);
        }

        if (preg_match('/^max-age=(\d{1,8})$/', $cacheControl, $matches) === 1) {
            return 'max-age='.min((int) $matches[1], 31_536_000);
        }

        if ($cacheControl === 'no-cache') {
            return 'no-cache';
        }

        return 'max-age='.(int) config('supabase-storage.default_cache_control', 3600);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['23505', '23000'], true);
    }
}
