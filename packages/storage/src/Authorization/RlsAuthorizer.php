<?php

namespace SupabaseLaravel\Storage\Authorization;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use SupabaseLaravel\Storage\Contracts\AdminResolver;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * Authorizer for the RLS mode: the request runs inside the `rls` middleware
 * transaction under the caller's Postgres role, so row access is decided by
 * the RLS policies of storage_buckets / storage_objects.
 *
 * - Reads trust the database: a row the caller cannot see is never loaded,
 *   so a loaded row is readable and listings need no extra filter.
 * - Writes are tested against the policies before any byte is accepted, the
 *   way Supabase Storage does it (supabase/storage, src/storage/database/knex.ts
 *   `testPermission`, used by src/storage/uploader.ts `canUpload`): the write
 *   is attempted inside a savepoint that is always rolled back.
 * - Bucket administration stays an application rule (AdminResolver); the
 *   storage_buckets policies enforce the same rule in the database.
 *
 * Fail closed: outside of a role switched context (rls middleware missing or
 * the rls package disabled), the connection role owns the tables and would
 * see every row, so every decision is refused.
 */
class RlsAuthorizer implements StorageAuthorizer
{
    /** SQLSTATE of an RLS violation (insufficient_privilege) and of a unique violation. */
    private const REFUSED = ['42501', '23505'];

    public function __construct(private readonly AdminResolver $admins) {}

    public function canManageBuckets(?Authenticatable $user): bool
    {
        return $this->admins->isAdmin($user) && $this->underRoleContext();
    }

    public function canViewBucket(?Authenticatable $user, Bucket $bucket): bool
    {
        return $this->underRoleContext();
    }

    public function canCreateObject(?Authenticatable $user, Bucket $bucket, string $name): bool
    {
        if ($user === null || ! $this->underRoleContext()) {
            return false;
        }

        return $this->probe(fn (ConnectionInterface $db): bool => $db->table((new StorageObject)->getTable())->insert([
            'id' => (string) Str::uuid(),
            'bucket_id' => $bucket->id,
            'name' => $name,
            'owner_id' => (string) $user->getAuthIdentifier(),
            'version' => (string) Str::uuid(),
        ]));
    }

    public function canReadObject(?Authenticatable $user, StorageObject $object): bool
    {
        return $this->underRoleContext();
    }

    public function canUpdateObject(?Authenticatable $user, StorageObject $object): bool
    {
        if ($user === null || ! $this->underRoleContext()) {
            return false;
        }

        return $this->probe(fn (ConnectionInterface $db): bool => $db->table((new StorageObject)->getTable())
            ->where('id', $object->id)
            ->update(['owner_id' => $object->owner_id]) === 1);
    }

    public function canDeleteObject(?Authenticatable $user, StorageObject $object): bool
    {
        if ($user === null || ! $this->underRoleContext()) {
            return false;
        }

        return $this->probe(fn (ConnectionInterface $db): bool => $db->table((new StorageObject)->getTable())
            ->where('id', $object->id)
            ->delete() === 1);
    }

    public function scopeVisibleBuckets(Builder $query, ?Authenticatable $user): Builder
    {
        return $this->underRoleContext() ? $query : $query->whereRaw('false');
    }

    public function scopeReadableObjects(Builder $query, ?Authenticatable $user, Bucket $bucket): Builder
    {
        return $this->underRoleContext() ? $query : $query->whereRaw('false');
    }

    /**
     * True when the connection runs under a role switched by SET ROLE (the
     * rls middleware, Rls::asUser()...), i.e. when the policies apply.
     */
    private function underRoleContext(): bool
    {
        $row = $this->connection()->selectOne('select current_user <> session_user as switched');

        return is_object($row) && (bool) (((array) $row)['switched'] ?? false);
    }

    /**
     * Run a write in a savepoint that is always rolled back and report
     * whether the policies let it through.
     *
     * @param  Closure(ConnectionInterface): bool  $write
     */
    private function probe(Closure $write): bool
    {
        $connection = $this->connection();
        $connection->beginTransaction();

        try {
            return $write($connection);
        } catch (QueryException $e) {
            if (in_array((string) ($e->errorInfo[0] ?? $e->getCode()), self::REFUSED, true)) {
                return false;
            }

            throw $e;
        } finally {
            $connection->rollBack();
        }
    }

    private function connection(): ConnectionInterface
    {
        return (new StorageObject)->getConnection();
    }
}
