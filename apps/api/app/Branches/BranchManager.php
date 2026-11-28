<?php

declare(strict_types=1);

namespace App\Branches;

use App\Models\DatabaseBranch;
use App\Models\DatabaseBranchOperation;
use App\Models\Platform\PlatformProject;
use App\Platform\Backup\DatabaseDumper;
use App\Platform\Provisioning\DatabaseProvisioner;
use App\Platform\Provisioning\PostgresDatabaseProvisioner;
use App\Platform\Provisioning\ProjectNames;
use App\Platform\Provisioning\ProjectProvisioner;
use App\Platform\Provisioning\ProvisioningException;
use App\Projects\ProjectContext;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Database branches of the installation (single mode) or of the project
 * being served (registry mode): a copy of its database, in a database and
 * under a login role of their own, to try a schema change before it reaches
 * production.
 *
 * - The source is always the database of the default connection: a branch
 *   belongs to that project (`project_ref`) and no other project sees it.
 * - The database and the role are <prefix><random>: a caller chooses the
 *   display name only, never an identifier of the cluster.
 * - The role has no cluster privilege and no membership; its database is
 *   closed to every other role (DatabaseProvisioner::secureDatabase).
 * - A copy goes through pg_dump / pg_restore (schema only unless asked), or
 *   CREATE DATABASE ... TEMPLATE for a copy with data when nobody is
 *   connected to the source.
 * - A merge applies definitions only (BranchDiff), in one transaction on the
 *   source, after a backup, under the lock of the project. It applies the
 *   diff that was read (its fingerprint is given back), and what makes the
 *   source run code of the branch, or opens something, is agreed to apart.
 *
 * @phpstan-import-type Change from BranchDiff
 * @phpstan-import-type SchemaSnapshot from BranchSchema
 */
class BranchManager
{
    public const NAME_PATTERN = '/^[a-z][a-z0-9_-]{1,39}$/';

    private const LOCK_NAMESPACE = 771_706;

    public function __construct(
        private readonly ProjectContext $context,
        private readonly DatabaseProvisioner $databases,
        private readonly DatabaseDumper $dumper,
        private readonly ProjectProvisioner $provisioner,
        private readonly BranchSchema $schema,
        private readonly BranchDiff $differ,
        private readonly BranchConnection $connections,
        private readonly SourceBackup $backup,
        private readonly DatabaseManager $db,
        private readonly Config $config,
        private readonly Filesystem $files,
    ) {}

    /** Whose branches the process sees: the installation, or the project being served. */
    public function projectRef(): string
    {
        return $this->context->current()->ref;
    }

    /**
     * @return Collection<int, DatabaseBranch>
     */
    public function list(): Collection
    {
        return DatabaseBranch::query()
            ->where('project_ref', $this->projectRef())
            ->whereNotIn('status', DatabaseBranch::HIDDEN)
            ->orderBy('name')
            ->get();
    }

    public function find(string $name): ?DatabaseBranch
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return null;
        }

        return DatabaseBranch::query()
            ->where('project_ref', $this->projectRef())
            ->where('name', $name)
            ->whereNotIn('status', DatabaseBranch::HIDDEN)
            ->first();
    }

    /**
     * @throws BranchException
     */
    public function findOrFail(string $name): DatabaseBranch
    {
        return $this->find($name) ?? throw new BranchException('branch_not_found', 'No such branch.', 404);
    }

    /** A branch the Studio may work on: ready and not expired. */
    public function usable(string $name): ?DatabaseBranch
    {
        $branch = $this->find($name);

        return $branch !== null && $branch->status === DatabaseBranch::STATUS_READY && ! $branch->expired() ? $branch : null;
    }

    /**
     * What is missing to create a branch here (empty: nothing).
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = [];

        if (trim((string) $this->config->get('database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.username')) === '') {
            return ['admin_role'];
        }

        try {
            if (! $this->databases->capable()) {
                $missing[] = 'admin_role';
            }
        } catch (Throwable) {
            $missing[] = 'admin_role';
        }

        if (! $this->dumper->available()) {
            $missing[] = 'pg_dump';
        }

        return $missing;
    }

    /**
     * @throws BranchException
     */
    public function create(string $name, bool $withData = false, ?string $requestedBy = null): DatabaseBranch
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new BranchException('invalid_name', 'A branch name is 2 to 40 characters: lower case letters, digits, hyphens and underscores, starting with a letter.');
        }

        $missing = $this->missing();

        if (in_array('admin_role', $missing, true)) {
            throw new BranchException('admin_role_missing', 'Branches need an administration role that can create databases and roles (PLATFORM_ADMIN_DB_USERNAME with CREATEDB and CREATEROLE).', 409);
        }

        if (in_array('pg_dump', $missing, true)) {
            throw new BranchException('tools_missing', 'pg_dump and pg_restore were not found (PROJECTS_BACKUP_BIN_PATH or DB_DUMP_BINARY_PATH).', 409);
        }

        $source = $this->source();

        return $this->locked(function () use ($name, $withData, $requestedBy, $source): DatabaseBranch {
            if ($this->find($name) !== null) {
                throw new BranchException('name_taken', 'A branch with this name already exists.', 409);
            }

            if ($this->list()->count() >= (int) $this->config->get('branches.max', 5)) {
                throw new BranchException('too_many_branches', 'The maximum number of branches is reached: delete one first.', 409);
            }

            $this->assertSourceClosed($source['database']);

            $identifier = $this->newIdentifier();
            $password = bin2hex(random_bytes(24));
            $hours = (int) $this->config->get('branches.ttl_hours', 168);

            $branch = DatabaseBranch::query()->create([
                'project_ref' => $this->projectRef(),
                'name' => $name,
                'source_database' => $source['database'],
                'db_name' => $identifier,
                'db_username' => $identifier,
                'db_password' => $password,
                'with_data' => $withData,
                'status' => DatabaseBranch::STATUS_CREATING,
                'created_by' => $requestedBy,
                'expires_at' => $hours > 0 ? Carbon::now()->addHours($hours) : null,
            ]);

            $this->traced($branch, 'create', $requestedBy, function () use ($branch, $source, $password, $withData): string {
                try {
                    $origin = $this->schema->snapshot($this->db->connection());
                    $fingerprint = $this->schema->fingerprint($origin);
                    $strategy = $this->copy($branch, $source, $password, $withData, $origin);

                    // The starting point is read from the branch itself: PostgreSQL
                    // may print a restored definition differently from the original
                    // one, and a later diff compares the branch with itself.
                    $snapshot = $this->connections->using($branch, fn ($connection) => $this->schema->snapshot($connection));

                    $branch->forceFill([
                        'status' => DatabaseBranch::STATUS_READY,
                        'strategy' => $strategy,
                        'source_schema' => (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'source_fingerprint' => $fingerprint,
                    ])->save();

                    return $strategy;
                } catch (Throwable $e) {
                    $this->dropQuietly($branch);
                    $branch->forceFill(['status' => DatabaseBranch::STATUS_FAILED, 'error' => $this->describe($e, [$password, $source['password']])])->save();

                    throw new BranchException('create_failed', 'The branch could not be created: '.$branch->error);
                }
            });

            return $branch;
        });
    }

    /**
     * Drops the database and the role of the branch. The row stays, marked
     * deleted.
     *
     * @throws BranchException
     */
    public function delete(DatabaseBranch $branch, ?string $requestedBy = null, string $type = 'delete'): void
    {
        $this->assertOwnDatabase($branch);

        $this->locked(function () use ($branch, $requestedBy, $type): void {
            $this->traced($branch, $type, $requestedBy, function () use ($branch): string {
                try {
                    $this->drop($branch);
                } catch (Throwable $e) {
                    throw new BranchException('delete_failed', 'The branch could not be deleted: '.$this->describe($e, [(string) $branch->db_password]), 409);
                }

                $branch->forceFill(['status' => DatabaseBranch::STATUS_DELETED, 'deleted_at' => Carbon::now(), 'source_schema' => null])->save();

                return $branch->db_name;
            });
        }, $branch->project_ref);
    }

    /**
     * Drops the branches whose time is over (and what a failed creation
     * left), the disposable databases of scratch() a dead process left
     * (their row expires after a few minutes), and the disposable databases
     * of this installation that no row names at all.
     *
     * @param  bool  $everyProject  registry mode, from the command line: the branches of every project
     * @return int databases dropped
     */
    public function prune(bool $everyProject = false): int
    {
        $branches = DatabaseBranch::query()
            ->when(! $everyProject, fn ($query) => $query->where('project_ref', $this->projectRef()))
            ->whereNotIn('status', [DatabaseBranch::STATUS_DELETED, DatabaseBranch::STATUS_MERGING, DatabaseBranch::STATUS_STRAY])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', Carbon::now())
            ->orderBy('id')
            ->get();

        $dropped = 0;

        foreach ($branches as $branch) {
            try {
                $this->delete($branch, 'prune', 'prune');
                $dropped++;
            } catch (BranchException) {
                // Traced on the branch; the next run tries again.
            }
        }

        try {
            $dropped += $this->collectStrays();
        } catch (Throwable $e) {
            logger()->warning('The disposable databases without a row could not be looked for.', ['error' => $this->describe($e)]);
        }

        return $dropped;
    }

    /**
     * The disposable databases nothing names any more: <prefix> + 16
     * characters, owned by the role of the same name, labelled by THIS
     * installation (another one may share the cluster and the prefix), and
     * without any row in the registry. One is dropped once it is older than
     * branches.orphan_minutes. When the cluster does not tell its age (the
     * files of a database are read by a superuser only), it is written down
     * (status `stray`) and dropped by a later pass, that much later, if
     * nobody is connected to it.
     *
     * @return int databases dropped
     */
    private function collectStrays(): int
    {
        if (trim((string) $this->config->get('database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.username')) === '') {
            return 0;
        }

        $minutes = (int) $this->config->get('branches.orphan_minutes', 30);
        $label = $this->scratchLabel();
        $dropped = 0;

        foreach ($this->databases->strayDatabases($this->prefix()) as $stray) {
            if (! hash_equals($label, $stray['label'])) {
                continue;
            }

            $row = DatabaseBranch::query()->where('db_name', $stray['name'])->first();

            if ($row !== null && $row->status !== DatabaseBranch::STATUS_STRAY) {
                continue;
            }

            $age = $stray['age_minutes'];

            if ($row === null && $age === null) {
                if ($stray['sessions'] === 0) {
                    DatabaseBranch::query()->create([
                        'project_ref' => $this->projectRef(),
                        'name' => 'stray-'.substr($stray['name'], -16),
                        'source_database' => '',
                        'db_name' => $stray['name'],
                        'db_username' => $stray['name'],
                        'db_password' => '',
                        'status' => DatabaseBranch::STATUS_STRAY,
                        'created_by' => 'prune',
                    ]);
                }

                continue;
            }

            $old = $row === null
                ? $age >= $minutes
                : $stray['sessions'] === 0 && $row->created_at !== null && $row->created_at->lte(Carbon::now()->subMinutes($minutes));

            if (! $old) {
                continue;
            }

            try {
                $this->drop(new DatabaseBranch(['source_database' => '', 'db_name' => $stray['name'], 'db_username' => $stray['name']]));
                $row?->delete();
                $dropped++;
            } catch (Throwable $e) {
                logger()->warning('A disposable database without a row could not be dropped.', ['database' => $stray['name'], 'error' => $this->describe($e)]);
            }
        }

        return $dropped;
    }

    /** What marks a disposable database as one of this installation, whatever the project. */
    private function scratchLabel(): string
    {
        return 'supabase-laravel scratch '.substr(hash_hmac('sha256', 'scratch-database', (string) $this->config->get('app.key')), 0, 24);
    }

    /**
     * What the branch changed since it was created (or last merged), as
     * changes and as the SQL a merge would run, and whether the source moved
     * meanwhile.
     *
     * `fingerprint` names the migration: a merge applies the one that was read, or nothing.
     *
     * @return array{changes: list<Change>, statements: list<string>, migration: string, fingerprint: string, destructive: int, code: int, security: int, source_changed: bool, branch_schema: SchemaSnapshot}
     *
     * @throws BranchException
     */
    public function diff(DatabaseBranch $branch): array
    {
        $this->assertReady($branch);

        $recorded = json_decode((string) $branch->source_schema, true);

        if (! is_array($recorded) || ! is_array($recorded['tables'] ?? null) || ! is_array($recorded['functions'] ?? null)) {
            throw new BranchException('branch_unusable', 'This branch has no record of the schema it was created from.', 409);
        }

        // A record written before the rights of the functions were read.
        $recorded['routines'] ??= [];

        foreach ($recorded['tables'] as $name => $table) {
            $recorded['tables'][$name]['expression_indexes'] ??= [];
        }

        /** @var SchemaSnapshot $base */
        $base = $recorded;

        try {
            $current = $this->connections->using($branch, fn ($connection) => $this->schema->snapshot($connection));
        } catch (Throwable $e) {
            throw new BranchException('branch_unreachable', 'The database of the branch could not be read: '.$this->describe($e, [(string) $branch->db_password]), 409);
        }

        $changes = $this->differ->compare($base, $current);
        $statements = $this->differ->statements($changes);
        $migration = $statements === [] ? '' : implode(";\n", $statements).";\n";
        $fingerprint = $this->schema->fingerprint($this->schema->snapshot($this->db->connection()));

        return [
            'changes' => $changes,
            'statements' => $statements,
            'migration' => $migration,
            'fingerprint' => hash('sha256', $migration),
            'destructive' => count(array_filter($changes, static fn (array $change): bool => $change['destructive'])),
            'code' => count(array_filter($changes, static fn (array $change): bool => $change['code'])),
            'security' => count(array_filter($changes, static fn (array $change): bool => $change['security'])),
            'source_changed' => $fingerprint !== $branch->source_fingerprint,
            'branch_schema' => $current,
        ];
    }

    /**
     * Applies the schema changes of the branch to the source, in one
     * transaction, after a backup of the source. Rows are never copied.
     *
     * @param  string  $expected  fingerprint of the diff that was read (diff()): another one is not merged
     * @param  bool  $acceptSourceChanges  merge although the source changed since the branch was created
     * @param  bool  $allowDestructive  merge although a change drops a table or a column, or changes a type
     * @param  bool  $allowCode  merge although the source will evaluate functions or expressions of the branch
     * @param  bool  $allowSecurity  merge although a change opens something (row level security, policies, grants, SECURITY DEFINER)
     * @return array{statements: list<string>, backup: string, security: list<string>}
     *
     * @throws BranchException
     */
    public function merge(
        DatabaseBranch $branch,
        string $expected,
        bool $acceptSourceChanges = false,
        bool $allowDestructive = false,
        bool $allowCode = false,
        bool $allowSecurity = false,
        ?string $requestedBy = null,
    ): array {
        $agreed = ['source' => $acceptSourceChanges, 'destructive' => $allowDestructive, 'code' => $allowCode, 'security' => $allowSecurity];

        $this->checkedDiff($branch, $expected, $agreed);
        $backup = $this->backup->run($requestedBy);

        return $this->locked(fn (): array => $this->exclusiveOfProject($requestedBy, function () use ($branch, $expected, $agreed, $requestedBy, $backup): array {
            // Read again under the lock: what is applied is what was read and agreed to.
            $diff = $this->checkedDiff($branch->refresh(), $expected, $agreed);
            $branch->forceFill(['status' => DatabaseBranch::STATUS_MERGING])->save();

            try {
                $this->traced($branch, 'merge', $requestedBy, function () use ($diff, $backup): string {
                    try {
                        $this->apply($diff['statements']);
                    } catch (Throwable $e) {
                        throw new BranchException('merge_failed', 'The merge failed and nothing was changed: '.$this->describe($e), 422);
                    }

                    return count($diff['statements']).' statements, backup '.$backup;
                });

                // From now on the branch is compared with what it has just
                // given (its own schema), and the source with what it has become:
                // what the source gained on its own is never undone by a later merge.
                $branch->forceFill([
                    'source_schema' => (string) json_encode($diff['branch_schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'source_fingerprint' => $this->schema->fingerprint($this->schema->snapshot($this->db->connection())),
                    'merged_at' => Carbon::now(),
                ]);
            } finally {
                $branch->forceFill(['status' => DatabaseBranch::STATUS_READY])->save();
            }

            return [
                'statements' => $diff['statements'],
                'backup' => $backup,
                'security' => array_values(array_map(
                    static fn (array $change): string => $change['action'].' '.$change['kind'].' '.($change['table'] !== null && $change['table'] !== $change['name'] ? $change['table'].'.' : '').$change['name'],
                    array_filter($diff['changes'], static fn (array $change): bool => $change['security']),
                )),
            ];
        }));
    }

    /**
     * @param  array{source: bool, destructive: bool, code: bool, security: bool}  $agreed
     * @return array{changes: list<Change>, statements: list<string>, migration: string, fingerprint: string, destructive: int, code: int, security: int, source_changed: bool, branch_schema: SchemaSnapshot}
     */
    private function checkedDiff(DatabaseBranch $branch, string $expected, array $agreed): array
    {
        if ($branch->expired()) {
            throw new BranchException('branch_expired', 'This branch has expired.', 409);
        }

        $diff = $this->diff($branch);

        if ($diff['statements'] === []) {
            throw new BranchException('nothing_to_merge', 'The schema of the branch is the one it was created from: nothing to merge.', 409);
        }

        if (! hash_equals($diff['fingerprint'], $expected)) {
            throw new BranchException('diff_changed', 'The branch changed since its differences were read: read them again before merging.', 409);
        }

        if ($diff['source_changed'] && ! $agreed['source']) {
            throw new BranchException('source_changed', 'The schema of the source changed since the branch was created: merging needs an explicit confirmation.', 409);
        }

        $this->assertAgreed($diff, $agreed);

        return $diff;
    }

    /**
     * The three agreements a set of changes may need before it reaches the
     * main database (a merge, or the push of declarative schema files).
     *
     * @param  array{destructive: int, code: int, security: int, ...}  $diff
     * @param  array{destructive: bool, code: bool, security: bool, ...}  $agreed
     *
     * @throws BranchException
     */
    public function assertAgreed(array $diff, array $agreed): void
    {
        if ($diff['destructive'] > 0 && ! $agreed['destructive']) {
            throw new BranchException('destructive_changes', 'The merge drops a table or a column, or changes a type: it needs an explicit confirmation.', 409);
        }

        if ($diff['code'] > 0 && ! $agreed['code']) {
            throw new BranchException('code_changes', 'The merge makes the main database evaluate functions or expressions written on the branch (function, check, index expression, default, generated column, policy): it needs an explicit confirmation.', 409);
        }

        if ($diff['security'] > 0 && ! $agreed['security']) {
            throw new BranchException('security_changes', 'The merge opens something (row level security switched off, policy dropped, replaced or added as permissive, grant to another role than the owner, SECURITY DEFINER function, function used by policies): it needs an explicit confirmation.', 409);
        }
    }

    /**
     * Runs the callback on a disposable, empty database: a database and a
     * login role of their own, named and closed exactly like a branch (no
     * cluster privilege, no membership, nobody else may connect, one
     * session at a time), with the extensions of the source except the ones
     * that reach the network or the files of the server
     * (declarative.refused_extensions). Both are dropped when the callback
     * returns or throws. The database is in the registry BEFORE it exists
     * (status `scratch`, a short `expires_at`): when the process dies, or
     * the drop fails, `branches:prune` drops it; the row goes with it
     * otherwise.
     *
     * @template T
     *
     * @param  Closure(Connection): T  $work  receives a connection opened as the disposable role
     * @return T
     *
     * @throws BranchException
     */
    public function scratch(Closure $work): mixed
    {
        if (in_array('admin_role', $this->missing(), true)) {
            throw new BranchException('admin_role_missing', 'A disposable database needs an administration role that can create databases and roles (PLATFORM_ADMIN_DB_USERNAME with CREATEDB and CREATEROLE).', 409);
        }

        $source = $this->source();

        return $this->locked(function () use ($work, $source): mixed {
            $this->assertSourceClosed($source['database']);

            $identifier = $this->newIdentifier();
            $password = bin2hex(random_bytes(24));
            $refused = array_map('strtolower', (array) $this->config->get('declarative.refused_extensions', []));
            // Written before anything is created: what a dead process leaves has a row, and `branches:prune` drops it.
            $scratch = DatabaseBranch::query()->create([
                'project_ref' => $this->projectRef(),
                'name' => 'scratch-'.substr($identifier, -16),
                'source_database' => $source['database'],
                'db_name' => $identifier,
                'db_username' => $identifier,
                'db_password' => $password,
                'status' => DatabaseBranch::STATUS_SCRATCH,
                'expires_at' => Carbon::now()->addMinutes(max(1, (int) $this->config->get('declarative.scratch_ttl_minutes', 15))),
            ]);

            try {
                $this->databases->ensureRole($identifier, $password, 1);
                $this->databases->ensureDatabase($identifier, $identifier);

                try {
                    $this->databases->labelDatabase($identifier, $this->scratchLabel());
                } catch (ProvisioningException $e) {
                    // Without its label the database is still in the registry; only the search for databases without a row skips it.
                    logger()->warning('A disposable database could not be labelled.', ['database' => $identifier, 'error' => $e->getMessage()]);
                }

                $this->databases->secureDatabase($identifier, $identifier, [], array_values(array_filter(
                    $this->schema->extensions($this->db->connection()),
                    static fn (string $extension): bool => ! in_array(strtolower(str_starts_with($extension, 'public.') ? substr($extension, 7) : $extension), $refused, true),
                )));
                $this->assertAlone($identifier, $identifier);

                return $this->connections->using($scratch, $work);
            } catch (BranchException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new BranchException('scratch_failed', 'The disposable database could not be used: '.$this->describe($e, [$password, $source['password']]), 409);
            } finally {
                try {
                    $this->drop($scratch);
                    $scratch->delete();
                } catch (Throwable $e) {
                    // Its row stays: `branches:prune` tries again once it has expired.
                    logger()->error('A disposable database could not be dropped.', ['database' => $identifier, 'error' => $this->describe($e, [$password, $source['password']])]);
                }
            }
        });
    }

    /**
     * Applies statements that were read and agreed to (the diff of
     * declarative schema files) the way a merge does: after a backup, under
     * the lock of the project, in one transaction. Refused when the schema
     * of the main database is no longer the one the statements were computed
     * against.
     *
     * @param  list<string>  $statements
     * @param  string  $sourceFingerprint  BranchSchema::fingerprint() of the main database when the diff was computed
     * @return string the backup
     *
     * @throws BranchException
     */
    public function applyReviewed(array $statements, string $sourceFingerprint, ?string $requestedBy = null): string
    {
        $backup = $this->backup->run($requestedBy);

        return $this->locked(fn (): string => $this->exclusiveOfProject($requestedBy, function () use ($statements, $sourceFingerprint, $backup): string {
            if (! hash_equals($sourceFingerprint, $this->schema->fingerprint($this->schema->snapshot($this->db->connection())))) {
                throw new BranchException('diff_changed', 'The schema of the main database changed since the differences were read: read them again.', 409);
            }

            try {
                $this->apply($statements);
            } catch (Throwable $e) {
                throw new BranchException('apply_failed', 'The changes failed and nothing was changed: '.$this->describe($e), 422);
            }

            return $backup;
        }));
    }

    /**
     * @throws BranchException
     */
    private function assertSourceClosed(string $database): void
    {
        try {
            $open = $this->databases->publicCanConnect($database);
        } catch (ProvisioningException $e) {
            throw new BranchException('create_failed', $e->getMessage(), 409);
        }

        if ($open && ! (bool) $this->config->get('branches.allow_open_source', false)) {
            throw new BranchException(
                'source_open',
                "Database {$database} accepts connections from every role, so the role of a branch could reach it: grant CONNECT to its own role, then REVOKE CONNECT ON DATABASE \"{$database}\" FROM PUBLIC (or set BRANCHES_ALLOW_OPEN_SOURCE).",
                409,
            );
        }
    }

    /**
     * @param  list<string>  $statements
     */
    private function apply(array $statements): void
    {
        $connection = $this->db->connection();
        $connection->beginTransaction();

        try {
            $pdo = $connection->getPdo();
            $pdo->exec(sprintf("set local lock_timeout = '%dms'", (int) $this->config->get('branches.lock_timeout_ms', 5000)));
            $pdo->exec(sprintf("set local statement_timeout = '%dms'", (int) $this->config->get('branches.statement_timeout_ms', 60000)));
            // A function may name a table the merge creates further down.
            $pdo->exec('set local check_function_bodies = off');

            foreach ($statements as $statement) {
                $pdo->exec($statement);
            }

            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string}  $source
     * @param  SchemaSnapshot  $origin  the schema of the source, whose rights a dumped copy is given back
     * @return string the strategy used
     */
    private function copy(DatabaseBranch $branch, array $source, string $password, bool $withData, array $origin): string
    {
        $database = $branch->db_name;
        $role = $branch->db_username;

        $this->databases->ensureRole($role, $password);

        if ($withData && $this->config->get('branches.strategy') !== 'dump') {
            try {
                $copied = $this->databases->copyDatabase($source['database'], $database, $role, $source['username']);
            } catch (ProvisioningException) {
                $copied = false;
            }

            if ($copied) {
                $this->databases->secureDatabase($database, $role, [], []);
                $this->assertAlone($database, $role);

                return 'template';
            }
        }

        $this->databases->ensureDatabase($database, $role);
        // No membership: the role of a branch is nobody else in the cluster.
        $this->databases->secureDatabase($database, $role, [], $this->schema->extensions($this->db->connection()));
        // Before anything is put in it: nobody came in while it was still open to PUBLIC.
        $this->assertAlone($database, $role);

        $directory = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'branch-'.bin2hex(random_bytes(8));
        $this->files->ensureDirectoryExists($directory, 0700);
        $dump = $directory.DIRECTORY_SEPARATOR.'source.dump';

        try {
            $this->dumper->dump($source, $dump, ! $withData);
            // Restored without any privilege (`otherRole`): the rights are given below, once the copy is whole.
            $this->dumper->restore(['database' => $database, 'username' => $role, 'password' => $password] + $source, $dump, false, true);
        } finally {
            // With data, the dump is the database in clear: it never outlives the copy.
            $this->files->delete($dump);
            $this->files->deleteDirectory($directory);
        }

        $grants = $this->differ->grants($origin);

        if ($grants !== []) {
            $this->connections->using($branch, static function ($connection) use ($grants): void {
                foreach ($grants as $statement) {
                    $connection->getPdo()->exec($statement);
                }
            });
        }

        return 'dump';
    }

    /**
     * The database has just been closed to PUBLIC, but a session opened
     * before that stays: with one of another role, the branch is not created.
     */
    private function assertAlone(string $database, string $role): void
    {
        if ($this->databases->foreignSessions($database, $role) > 0) {
            throw new BranchException('foreign_session', 'A session of another role was connected to the database of the branch before it was closed: the branch is dropped.', 409);
        }
    }

    private function drop(DatabaseBranch $branch): void
    {
        $this->assertOwnDatabase($branch);
        $this->connections->deactivate();
        $this->databases->dropDatabase($branch->db_name, $branch->db_username);
        $this->databases->dropRole($branch->db_username);
    }

    private function dropQuietly(DatabaseBranch $branch): void
    {
        try {
            $this->drop($branch);
        } catch (Throwable) {
            // `branches:delete` finishes the cleanup.
        }
    }

    /**
     * The database of a branch is one this class named, never the source,
     * the registry or a database of the cluster itself.
     */
    private function assertOwnDatabase(DatabaseBranch $branch): void
    {
        $prefix = $this->prefix();
        $reserved = array_map('strtolower', array_filter([
            (string) $this->config->get('database.connections.platform.database'),
            (string) $this->config->get('database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.database'),
            (string) $this->config->get('database.connections.'.$this->config->get('database.default').'.database'),
            $this->context->base()->dbName,
            $branch->source_database,
            'postgres', 'template0', 'template1',
        ]));

        if (preg_match('/^'.preg_quote($prefix, '/').'[a-z0-9]{16}$/', $branch->db_name) !== 1
            || $branch->db_username !== $branch->db_name
            || in_array(strtolower($branch->db_name), $reserved, true)) {
            throw new BranchException('branch_protected', 'This is not the database of a branch: left untouched.', 409);
        }
    }

    private function assertReady(DatabaseBranch $branch): void
    {
        if ($branch->project_ref !== $this->projectRef()) {
            throw new BranchException('branch_not_found', 'No such branch.', 404);
        }

        if ($branch->status !== DatabaseBranch::STATUS_READY) {
            throw new BranchException('branch_not_ready', 'This branch is not ready ('.$branch->status.').', 409);
        }
    }

    /**
     * @return array{host: string, port: string, database: string, username: string, password: string}
     */
    private function source(): array
    {
        $connection = (array) $this->config->get('database.connections.'.$this->config->get('database.default'));

        if (($connection['driver'] ?? null) !== 'pgsql' || ! empty($connection['url']) || trim((string) ($connection['database'] ?? '')) === '') {
            throw new BranchException('source_unsupported', 'Branches need a PostgreSQL database described by DB_HOST, DB_DATABASE and DB_USERNAME (not DB_URL).', 409);
        }

        return [
            'host' => (string) ($connection['host'] ?? '127.0.0.1'),
            'port' => (string) ($connection['port'] ?? '5432'),
            'database' => (string) $connection['database'],
            'username' => (string) ($connection['username'] ?? ''),
            'password' => (string) ($connection['password'] ?? ''),
        ];
    }

    private function prefix(): string
    {
        $prefix = (string) $this->config->get('branches.name_prefix', 'br_');

        if (preg_match('/^[a-z_][a-z0-9_]{0,30}$/', $prefix) !== 1) {
            throw new BranchException('invalid_prefix', 'branches.name_prefix must be a short lower case identifier.', 409);
        }

        return $prefix;
    }

    private function newIdentifier(): string
    {
        return $this->prefix().substr(ProjectNames::randomRef(), 0, 16);
    }

    /**
     * One traced operation of a branch: its outcome, who asked, and the
     * clean error of a failure (which is thrown again).
     *
     * @param  Closure(): string  $work  returns the detail kept in the trace
     */
    private function traced(DatabaseBranch $branch, string $type, ?string $requestedBy, Closure $work): void
    {
        $operation = DatabaseBranchOperation::query()->create([
            'branch_id' => $branch->id,
            'type' => $type,
            'status' => 'running',
            'requested_by' => $requestedBy,
            'started_at' => Carbon::now(),
        ]);

        try {
            $detail = $work();
            $operation->forceFill(['status' => 'done', 'detail' => $detail, 'finished_at' => Carbon::now()])->save();
        } catch (Throwable $e) {
            $operation->forceFill(['status' => 'failed', 'error' => $this->describe($e), 'finished_at' => Carbon::now()])->save();

            throw $e;
        }
    }

    /**
     * Session advisory lock on the connection of the registry, keyed by the
     * project: one branch operation at a time per project.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function locked(Closure $work, ?string $ref = null): mixed
    {
        $connection = $this->db->connection(DatabaseBranch::registryConnection());
        $key = crc32($ref ?? $this->projectRef()) & 0x7FFFFFFF;
        $postgres = $connection instanceof PostgresConnection;

        if ($postgres && ! (bool) ($connection->selectOne('select pg_try_advisory_lock(?, ?) as locked', [self::LOCK_NAMESPACE, $key])->locked ?? false)) {
            throw new BranchException('operation_in_progress', 'Another branch operation is running.', 409);
        }

        try {
            return $work();
        } finally {
            if ($postgres) {
                try {
                    $connection->selectOne('select pg_advisory_unlock(?, ?) as unlocked', [self::LOCK_NAMESPACE, $key]);
                } catch (Throwable) {
                    // The connection is gone, and the lock with it.
                }
            }
        }
    }

    /**
     * Registry mode: the merge is also one operation of the project
     * (`branch_merge` in project_operations), so no backup, restore or
     * migration of the project runs meanwhile.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function exclusiveOfProject(?string $requestedBy, Closure $work): mixed
    {
        if (! $this->context->isRegistry()) {
            return $work();
        }

        $project = PlatformProject::query()->where('ref', $this->projectRef())->first();

        if ($project === null) {
            throw new BranchException('project_not_found', 'The project is not in the registry.', 409);
        }

        // exclusive() records a failure instead of throwing it: kept here to throw it again.
        $outcome = new class
        {
            public mixed $result = null;

            public ?Throwable $failure = null;
        };

        try {
            $this->provisioner->exclusive($project, 'branch_merge', $requestedBy, function () use ($work, $outcome): void {
                try {
                    $outcome->result = $work();
                } catch (Throwable $e) {
                    $outcome->failure = $e;

                    throw $e;
                }
            });
        } catch (ProvisioningException $e) {
            throw new BranchException('operation_in_progress', $e->getMessage(), 409);
        }

        if ($outcome->failure !== null) {
            throw $outcome->failure;
        }

        return $outcome->result;
    }

    /**
     * @param  list<string>  $secrets
     */
    private function describe(Throwable $e, array $secrets = []): string
    {
        if ($e instanceof BranchException) {
            return $e->getMessage();
        }

        return $this->provisioner->describe($e, $secrets);
    }
}
