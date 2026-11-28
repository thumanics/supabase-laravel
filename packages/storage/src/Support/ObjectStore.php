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
use SupabaseLaravel\Storage\Contracts\DatabaseContext;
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
 * on overwrite), and the previous version is removed after commit (of the
 * outermost transaction, e.g. the one of the rls middleware). A failure at
 * any step leaves the previous object intact.
 */
class ObjectStore
{
    public function __construct(
        private readonly StorageAuthorizer $authorizer,
        private readonly MimeSniffer $sniffer,
        private readonly DatabaseContext $context,
    ) {}

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('supabase-storage.disk'));
    }

    public function authorizer(): StorageAuthorizer
    {
        return $this->authorizer;
    }

    public function context(): DatabaseContext
    {
        return $this->context;
    }

    /**
     * Bucket an object read or delete targets. Its row (limits, public flag)
     * is read as the service, like Supabase Storage which loads the bucket
     * as superuser: the owner of an object keeps reading and deleting it in
     * a bucket they cannot list, the object policies decide.
     *
     * Writes (upload, copy / move destination, TUS, signed upload URL)
     * resolve their bucket with visibleBucket(): one writes only into a
     * bucket one sees, and that takes one's writes (object policies).
     */
    public function bucket(string $bucketId): Bucket
    {
        $id = PathGuard::bucketId($bucketId);
        $bucket = $this->context->asService(fn (): ?Bucket => Bucket::query()->find($id));

        if (! $bucket instanceof Bucket) {
            throw StorageException::bucketNotFound();
        }

        return $bucket;
    }

    /**
     * Bucket the user may see (a hidden bucket answers 404, like a missing
     * one). Read under the caller's own context: in RLS mode the
     * storage_buckets policies hide the private buckets of others.
     */
    public function visibleBucket(string $bucketId, ?Authenticatable $user): Bucket
    {
        $bucket = Bucket::query()->find(PathGuard::bucketId($bucketId));

        if (! $bucket instanceof Bucket
            || (! $this->authorizer->canViewBucket($user, $bucket) && ! $this->authorizer->canManageBuckets($user))) {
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
     *
     * Answers, the same in both authorization modes:
     * - bucket that does not take the caller's writes: 403, whether the name
     *   is free or taken;
     * - name taken (by an object the caller may or may not read), no upsert:
     *   409 duplicate. Like Supabase Storage (unique violation mapped to
     *   ResourceAlreadyExists, supabase/storage src/storage/database/knex.ts),
     *   this tells a writer that the name exists: accepted, object names
     *   are unique per bucket;
     * - name taken, upsert: 403 unless the caller may overwrite the object;
     * - replace (PUT) of an object the caller cannot read: 404, like a
     *   missing one.
     */
    public function assertCanWrite(Bucket $bucket, string $name, ?Authenticatable $user, bool $upsert, bool $mustExist = false): ?StorageObject
    {
        $existing = $this->find($bucket, $name);

        if ($existing !== null && ! $this->authorizer->canReadObject($user, $existing)) {
            $existing = null;
        }

        if ($existing === null) {
            if ($mustExist) {
                throw StorageException::objectNotFound();
            }

            if (! $this->authorizer->canCreateObject($user, $bucket, $name)) {
                throw StorageException::forbidden('new row violates the storage policy');
            }

            if ($this->nameTaken($bucket, $name)) {
                throw $upsert
                    ? StorageException::forbidden('You are not allowed to overwrite this object')
                    : StorageException::duplicate();
            }

            return null;
        }

        if (! $upsert) {
            if (! $this->authorizer->canCreateObject($user, $bucket, $name)) {
                throw StorageException::forbidden('new row violates the storage policy');
            }

            throw StorageException::duplicate();
        }

        if (! $this->authorizer->canUpdateObject($user, $existing)) {
            throw StorageException::forbidden('You are not allowed to overwrite this object');
        }

        return $existing;
    }

    /**
     * Whether an object holds the name, readable by the caller or not (read
     * as the service: in RLS mode the rows of others are invisible).
     */
    private function nameTaken(Bucket $bucket, string $name): bool
    {
        return $this->context->asService(fn (): bool => StorageObject::query()
            ->where('bucket_id', $bucket->id)
            ->where('name', $name)
            ->exists());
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

        $changes = [
            'bucket_id' => $destinationBucket->id,
            'name' => $destinationName,
        ];

        try {
            // A query update (not save()) to get the row count: under RLS a
            // refused row is skipped silently instead of raising an error.
            $updated = StorageObject::query()->whereKey($source->id)->update($changes);
        } catch (QueryException $e) {
            throw $this->translate($e);
        }

        if ($updated !== 1) {
            throw StorageException::forbidden('You are not allowed to move this object');
        }

        $source->forceFill($changes)->syncOriginal();

        return $source->setRelation('bucket', $destinationBucket);
    }

    /**
     * Delete the given objects (rows first, then bytes) and return the ones
     * actually deleted. Under RLS a row the policies refuse is skipped
     * silently by DELETE: its bytes must stay, so only the rows reported by
     * RETURNING lose their bytes.
     *
     * @param  Collection<int, StorageObject>  $objects
     * @return Collection<int, StorageObject>
     */
    public function delete(Collection $objects): Collection
    {
        if ($objects->isEmpty()) {
            return $objects;
        }

        $ids = $objects->pluck('id')->map(fn (mixed $id): string => (string) $id)->values()->all();
        $connection = (new StorageObject)->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable((new StorageObject)->getTable());

        $deletedIds = array_map(
            static fn (object $row): string => (string) (((array) $row)['id'] ?? ''),
            $connection->select(
                "delete from {$table} where id in (".implode(', ', array_fill(0, count($ids), '?')).') returning id',
                $ids,
            ),
        );

        $deleted = $objects->filter(fn (StorageObject $object): bool => in_array((string) $object->id, $deletedIds, true))->values();

        // Bytes go once the rows are gone for good: the request transaction
        // (rls middleware) may still roll the deletion back.
        $connection->afterCommit(function () use ($deleted): void {
            foreach ($deleted as $object) {
                $this->deleteKey($object->diskKey());
            }
        });

        return $deleted;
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

            if (str_starts_with($key, 'objects/')) {
                $this->disk()->deleteDirectory(StorageObject::transformDirectoryFor(basename($key)));
            }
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
                // In the transaction that writes the row: the total is read under a lock it holds until it commits.
                $this->assertWithinQuota((int) ($metadata['size'] ?? 0));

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

            throw $e instanceof QueryException ? $this->translate($e) : $e;
        }

        if ($previousVersion !== null) {
            $previousKey = StorageObject::diskKeyFor($previousVersion);
            (new StorageObject)->getConnection()->afterCommit(fn () => $this->deleteKey($previousKey));
        }

        return $object;
    }

    /**
     * Total size the installation allows for every object together
     * (`supabase-storage.max_total_bytes`, null: no ceiling). Counted as the
     * service: under RLS the caller only sees its own rows.
     *
     * Called inside the transaction of the write, it first takes an advisory
     * lock for that transaction (advisory locks are per database, so the key
     * is the one of this installation or project): two uploads at once
     * cannot both read the total before either is counted.
     */
    private function assertWithinQuota(int $size): void
    {
        $max = config('supabase-storage.max_total_bytes');

        if (! is_int($max)) {
            return;
        }

        $connection = DB::connection();

        if ($connection->getDriverName() === 'pgsql' && $connection->transactionLevel() > 0) {
            $connection->select("select pg_advisory_xact_lock(hashtext('storage-quota:' || current_database()))");
        }

        $used = (int) $this->context->asService(fn (): mixed => StorageObject::query()
            ->selectRaw("coalesce(sum((metadata->>'size')::bigint), 0) as total")
            ->value('total'));

        if ($used + $size > $max) {
            throw StorageException::quotaExceeded();
        }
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

    /**
     * Database refusals in the storage error format: a unique violation is a
     * duplicate (409), an RLS violation (SQLSTATE 42501, WITH CHECK failed or
     * missing privilege) is a 403 like Supabase's "new row violates
     * row-level security policy".
     */
    private function translate(QueryException $e): Throwable
    {
        if ($this->isUniqueViolation($e)) {
            return StorageException::duplicate();
        }

        if ((string) $e->getCode() === '42501') {
            return StorageException::forbidden('new row violates row-level security policy');
        }

        return $e;
    }
}
