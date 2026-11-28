<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Authorization;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SupabaseLaravel\Storage\Contracts\AdminResolver;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;
use SupabaseLaravel\Storage\Exceptions\MissingRoleContextException;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;
use WeakMap;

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
 * - Without a user, only the service writes and manages buckets: a role that
 *   bypasses row level security (`service_role`, which the application's
 *   `rls` middleware takes for a verified secret key), as in Supabase.
 *
 * Fail closed: outside of a role switched context (rls middleware missing or
 * the rls package disabled), the connection role owns the tables and would
 * see every row, so every decision is refused. That state is a
 * misconfiguration: it is logged as a warning, and thrown
 * (MissingRoleContextException) when APP_DEBUG is on.
 */
class RlsAuthorizer implements StorageAuthorizer
{
    /** SQLSTATE of an RLS violation / missing privilege. */
    private const RLS_VIOLATION = '42501';

    /** SQLSTATE of a unique violation. */
    private const UNIQUE_VIOLATION = '23505';

    /**
     * Whether the connection runs under a switched role, per transaction:
     * the role is set with SET LOCAL by the rls contexts, so it holds for
     * the whole transaction (savepoint) it was read in.
     *
     * @var WeakMap<DatabaseTransactionRecord, bool>
     */
    private WeakMap $roleContexts;

    /**
     * Whether that role bypasses row level security, per transaction.
     *
     * @var WeakMap<DatabaseTransactionRecord, bool>
     */
    private WeakMap $serviceContexts;

    private bool $reported = false;

    public function __construct(private readonly AdminResolver $admins)
    {
        $this->roleContexts = new WeakMap;
        $this->serviceContexts = new WeakMap;
    }

    /**
     * An administrator, or the service (no user, under a role that bypasses
     * row level security: Supabase's `service_role`).
     */
    public function canManageBuckets(?Authenticatable $user): bool
    {
        if ($user === null) {
            return $this->underServiceRole();
        }

        return $this->admins->isAdmin($user) && $this->underRoleContext();
    }

    public function canViewBucket(?Authenticatable $user, Bucket $bucket): bool
    {
        return $this->underRoleContext();
    }

    /**
     * The insert is tested with the target name. PostgreSQL checks the
     * WITH CHECK of the policies before the unique index, so a unique
     * violation means the policies let the row through: the name conflict
     * itself is answered by ObjectStore (409 duplicate, like Supabase).
     */
    public function canCreateObject(?Authenticatable $user, Bucket $bucket, string $name): bool
    {
        if ($user === null) {
            return $this->underServiceRole();
        }

        if (! $this->underRoleContext()) {
            return false;
        }

        return $this->probe(fn (Connection $db): bool => $db->table((new StorageObject)->getTable())->insert([
            'id' => (string) Str::uuid(),
            'bucket_id' => $bucket->id,
            'name' => $name,
            'owner_id' => (string) $user->getAuthIdentifier(),
            'version' => (string) Str::uuid(),
        ]), [self::UNIQUE_VIOLATION]);
    }

    public function canReadObject(?Authenticatable $user, StorageObject $object): bool
    {
        return $this->underRoleContext();
    }

    public function canUpdateObject(?Authenticatable $user, StorageObject $object): bool
    {
        if ($user === null) {
            return $this->underServiceRole();
        }

        if (! $this->underRoleContext()) {
            return false;
        }

        return $this->probe(fn (Connection $db): bool => $db->table((new StorageObject)->getTable())
            ->where('id', $object->id)
            ->update(['owner_id' => $object->owner_id]) === 1);
    }

    public function canDeleteObject(?Authenticatable $user, StorageObject $object): bool
    {
        if ($user === null) {
            return $this->underServiceRole();
        }

        if (! $this->underRoleContext()) {
            return false;
        }

        return $this->probe(fn (Connection $db): bool => $db->table((new StorageObject)->getTable())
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
     * Asked to the database once per transaction (a bulk delete makes one
     * decision per object).
     */
    private function underRoleContext(): bool
    {
        $connection = $this->connection();
        $transaction = $this->currentTransaction($connection);

        if ($transaction !== null && isset($this->roleContexts[$transaction])) {
            return $this->roleContexts[$transaction];
        }

        $row = $connection->selectOne('select current_user <> session_user as switched');
        $switched = is_object($row) && (bool) (((array) $row)['switched'] ?? false);

        if ($transaction !== null) {
            $this->roleContexts[$transaction] = $switched;
        }

        if (! $switched) {
            $this->reportMissingRoleContext();
        }

        return $switched;
    }

    /**
     * True when the switched role bypasses row level security: the
     * `service_role` the rls middleware takes for a verified secret key
     * without a user (Supabase's service key writes and manages buckets
     * whatever the policies). Without a user, nothing else writes. Asked
     * once per transaction, like the role context.
     */
    private function underServiceRole(): bool
    {
        if (! $this->underRoleContext()) {
            return false;
        }

        $connection = $this->connection();
        $transaction = $this->currentTransaction($connection);

        if ($transaction !== null && isset($this->serviceContexts[$transaction])) {
            return $this->serviceContexts[$transaction];
        }

        $row = $connection->selectOne('select rolbypassrls as bypass from pg_roles where rolname = current_user');
        $bypass = is_object($row) && (bool) (((array) $row)['bypass'] ?? false);

        if ($transaction !== null) {
            $this->serviceContexts[$transaction] = $bypass;
        }

        return $bypass;
    }

    /**
     * Record of the innermost open transaction (or savepoint) of the
     * connection; null outside of a transaction, where nothing is memoised.
     */
    private function currentTransaction(Connection $connection): ?DatabaseTransactionRecord
    {
        $level = $connection->transactionLevel();

        if ($level < 1 || ! app()->bound('db.transactions')) {
            return null;
        }

        /** @var DatabaseTransactionsManager $manager */
        $manager = app('db.transactions');
        $name = $connection->getName();

        return $manager->getPendingTransactions()->last(
            fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $name && $transaction->level === $level,
        );
    }

    /**
     * @throws MissingRoleContextException when APP_DEBUG is on
     */
    private function reportMissingRoleContext(): void
    {
        $exception = MissingRoleContextException::make();

        if (! $this->reported) {
            $this->reported = true;
            Log::warning($exception->getMessage());
        }

        if ((bool) config('app.debug')) {
            throw $exception;
        }
    }

    /**
     * Run a write in a savepoint that is always rolled back and report
     * whether the policies let it through.
     *
     * @param  Closure(Connection): bool  $write
     * @param  list<string>  $passed  SQLSTATEs raised after the policies accepted the row
     */
    private function probe(Closure $write, array $passed = []): bool
    {
        $connection = $this->connection();
        $connection->beginTransaction();

        try {
            return $write($connection);
        } catch (QueryException $e) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());

            if (in_array($state, $passed, true)) {
                return true;
            }

            if (in_array($state, [self::RLS_VIOLATION, self::UNIQUE_VIOLATION], true)) {
                return false;
            }

            throw $e;
        } finally {
            $connection->rollBack();
        }
    }

    private function connection(): Connection
    {
        return (new StorageObject)->getConnection();
    }
}
