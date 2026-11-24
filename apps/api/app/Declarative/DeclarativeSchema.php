<?php

declare(strict_types=1);

namespace App\Declarative;

use App\Branches\BranchDiff;
use App\Branches\BranchException;
use App\Branches\BranchManager;
use App\Branches\BranchSchema;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use PDO;
use Symfony\Component\Finder\SplFileInfo;
use Throwable;

/**
 * Declarative schemas: versioned SQL files that describe the wanted state of
 * the schema `public` (tables, columns, constraints, indexes, row level
 * security and policies, grants, functions).
 *
 * Nothing here writes SQL of its own: the files of a dump are the statements
 * BranchDiff gives between an empty schema and the snapshot of BranchSchema,
 * and a diff is BranchDiff between the main database and a DISPOSABLE
 * database (BranchManager::scratch) the files were loaded into. The files
 * are executed there and nowhere else, under a role without any right on
 * another database, after StatementGuard refused whatever is not a
 * definition. What reaches the main database is the SQL BranchDiff built
 * from the catalogs of that disposable database, through the path of a
 * merge (BranchManager::applyReviewed).
 *
 * `public` also holds the tables of the platform: a table or a function no
 * file declares is LEFT ALONE unless `prune` is asked for.
 *
 * Views, triggers and custom types are not read by BranchSchema: a file may
 * define them (they load in the disposable database) but they are not
 * compared.
 *
 * @phpstan-import-type Change from BranchDiff
 * @phpstan-import-type SchemaSnapshot from BranchSchema
 *
 * @phpstan-type SchemaDiff array{target: string, changes: list<Change>, statements: list<string>, migration: string, fingerprint: string, destructive: int, code: int, security: int, prune: bool, down: list<string>, source_fingerprint: string}
 */
class DeclarativeSchema
{
    private const EMPTY = ['tables' => [], 'functions' => [], 'routines' => []];

    private const FILE_PATTERN = '#^[A-Za-z0-9_][A-Za-z0-9_.-]*(/[A-Za-z0-9_][A-Za-z0-9_.-]*)*\.sql\z#';

    /** query_canceled (statement_timeout) and lock_not_available (lock_timeout). */
    private const TIMEOUT_STATES = ['57014', '55P03'];

    public function __construct(
        private readonly BranchManager $branches,
        private readonly BranchSchema $schema,
        private readonly BranchDiff $differ,
        private readonly StatementGuard $guard,
        private readonly DatabaseManager $db,
        private readonly Config $config,
        private readonly Filesystem $files,
    ) {}

    /**
     * The current schema as files: one per table, `functions.sql` and
     * `policies.sql`. Sorted and stable: the same schema gives the same bytes.
     *
     * @return array<string, string> relative path => SQL
     */
    public function dump(): array
    {
        $snapshot = $this->schema->snapshot($this->db->connection());
        $tables = [];
        $functions = [];
        $policies = [];

        foreach ($this->differ->compare(self::EMPTY, $snapshot) as $change) {
            if ($change['kind'] === 'policy') {
                $policies[(string) $change['table']][] = $change['statements'];
            } elseif ($change['table'] === null) {
                $functions[] = $change['statements'];
            } else {
                $tables[$change['table']][] = $change['statements'];
            }
        }

        $files = [];
        ksort($tables, SORT_STRING);
        ksort($policies, SORT_STRING);

        foreach ($tables as $name => $groups) {
            $files['tables/'.$this->fileName((string) $name).'.sql'] = "-- Table public.{$this->oneLine((string) $name)}\n\n".$this->render($groups);
        }

        if ($functions !== []) {
            $files['functions.sql'] = "-- Functions and procedures of the schema public, with who may execute them\n\n".$this->render($functions, "\n");
        }

        if ($policies !== []) {
            $body = '';

            foreach ($policies as $name => $groups) {
                $body .= "-- public.{$this->oneLine((string) $name)}\n".$this->render($groups)."\n";
            }

            $files['policies.sql'] = "-- Row policies of the schema public\n\n".rtrim($body)."\n";
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * Writes a dump to a directory. A `.sql` file of `tables/` that
     * describes no table of the database (a table that is gone, or one that
     * was written by hand and not applied yet) is reported, and only removed
     * when `clean` is asked for.
     *
     * @param  array<string, string>  $files
     * @return array{written: int, stale: list<string>, removed: int}
     */
    public function write(string $directory, array $files, bool $clean = false): array
    {
        $directory = rtrim($directory, '/\\');
        $this->files->ensureDirectoryExists($directory.'/tables');
        $removed = 0;
        $stale = [];

        foreach ([...$this->files->glob($directory.'/tables/*.sql'), $directory.'/functions.sql', $directory.'/policies.sql'] as $existing) {
            $relative = str_replace('\\', '/', substr((string) $existing, strlen($directory) + 1));

            if (! isset($files[$relative]) && $this->files->exists((string) $existing)) {
                $stale[] = $relative;

                if ($clean) {
                    $this->files->delete((string) $existing);
                    $removed++;
                }
            }
        }

        foreach ($files as $path => $sql) {
            $this->files->put($directory.'/'.$path, $sql);
        }

        return ['written' => count($files), 'stale' => $stale, 'removed' => $removed];
    }

    /**
     * The `.sql` files of a directory (sub directories included), sorted.
     *
     * @return array<string, string> relative path => SQL
     *
     * @throws BranchException
     */
    public function read(string $directory): array
    {
        if (! $this->files->isDirectory($directory)) {
            throw new BranchException('schema_files_missing', "No schema directory {$directory}: run schema:dump first.", 404);
        }

        $files = [];

        foreach ($this->files->allFiles($directory) as $file) {
            /** @var SplFileInfo $file */
            if (strtolower($file->getExtension()) === 'sql') {
                $files[str_replace('\\', '/', $file->getRelativePathname())] = $file->getContents();
            }
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * What the main database lacks to be what the files describe.
     *
     * @param  array<string, string>  $files  relative path => SQL
     * @param  bool  $prune  also drop the tables and the functions no file declares
     * @return SchemaDiff
     *
     * @throws BranchException
     */
    public function diff(array $files, bool $prune = false): array
    {
        $statements = $this->guarded($files);

        $support = $this->support($this->db->connection());
        $current = $this->schema->snapshot($this->db->connection());

        /** @var SchemaSnapshot $declared */
        $declared = $this->branches->scratch(fn (Connection $connection): array => $this->declared($connection, $support, $statements, $current));

        $base = $prune ? $current : $this->declaredOnly($current, $declared);

        $changes = $this->differ->compare($base, $declared);
        $sql = $this->differ->statements($changes);
        $migration = $sql === [] ? '' : implode(";\n", $sql).";\n";
        $count = static fn (string $flag): int => count(array_filter($changes, static fn (array $change): bool => $change[$flag]));

        return [
            'target' => $this->branches->projectRef(),
            'changes' => $changes,
            'statements' => $sql,
            'migration' => $migration,
            'fingerprint' => hash('sha256', $migration),
            'destructive' => $count('destructive'),
            'code' => $count('code'),
            'security' => $count('security'),
            'prune' => $prune,
            'down' => $this->differ->statements($this->differ->compare($declared, $base)),
            'source_fingerprint' => $this->schema->fingerprint($current),
        ];
    }

    /**
     * Makes the main database what the files describe: the diff is computed
     * again, must be the one that was read (`expected`), and each kind of
     * risk must have been agreed to. Then a backup, the lock of the project
     * and one transaction, as for a merge.
     *
     * @param  array<string, string>  $files
     * @param  bool  $byToken  asked through the API with a token: code and security changes also need the installation to allow them (declarative.allow_code_push, declarative.allow_security_push)
     * @return array{statements: list<string>, backup: string, security: list<string>}
     *
     * @throws BranchException
     */
    public function apply(array $files, string $expected, bool $prune = false, bool $allowDestructive = false, bool $allowCode = false, bool $allowSecurity = false, ?string $requestedBy = null, bool $byToken = false): array
    {
        $diff = $this->diff($files, $prune);

        if ($diff['statements'] === []) {
            throw new BranchException('nothing_to_apply', 'The main database already is what the files describe: nothing to apply.', 409);
        }

        if (! hash_equals($diff['fingerprint'], $expected)) {
            throw new BranchException('diff_changed', 'The differences are not the ones that were read: read them again before applying.', 409);
        }

        if ($byToken) {
            // Whatever the client agreed to: the installation decides what a token may push.
            if ($diff['code'] > 0 && ! (bool) $this->config->get('declarative.allow_code_push', false)) {
                throw new BranchException('code_push_disabled', 'This push makes the main database evaluate code of the files (function, check, index expression, default, generated column, policy), which this installation does not let a token do (DECLARATIVE_ALLOW_CODE_PUSH): write a migration with `php artisan schema:diff --write` instead.', 403);
            }

            if ($diff['security'] > 0 && ! (bool) $this->config->get('declarative.allow_security_push', false)) {
                throw new BranchException('security_push_disabled', 'This push opens something (row level security, policy, grant, SECURITY DEFINER function), which this installation does not let a token do (DECLARATIVE_ALLOW_SECURITY_PUSH): write a migration with `php artisan schema:diff --write` instead.', 403);
            }
        }

        $this->branches->assertAgreed($diff, ['destructive' => $allowDestructive, 'code' => $allowCode, 'security' => $allowSecurity]);

        $backup = $this->branches->applyReviewed($diff['statements'], $diff['source_fingerprint'], $requestedBy);

        return [
            'statements' => $diff['statements'],
            'backup' => $backup,
            'security' => array_values(array_map(
                static fn (array $change): string => $change['action'].' '.$change['kind'].' '.($change['table'] !== null && $change['table'] !== $change['name'] ? $change['table'].'.' : '').$change['name'],
                array_filter($diff['changes'], static fn (array $change): bool => $change['security']),
            )),
        ];
    }

    /**
     * Writes the diff as a Laravel migration: `up()` runs its SQL, `down()`
     * the SQL that goes back, or throws when going back would not bring back
     * what `up()` dropped.
     *
     * @param  SchemaDiff  $diff
     * @return string the path of the migration
     *
     * @throws BranchException
     */
    public function writeMigration(array $diff, string $directory, string $name = ''): string
    {
        if ($diff['statements'] === []) {
            throw new BranchException('nothing_to_apply', 'The main database already is what the files describe: no migration to write.', 409);
        }

        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
        $slug = $slug === '' ? substr($diff['fingerprint'], 0, 8) : substr($slug, 0, 60);
        $path = rtrim($directory, '/\\').'/'.Carbon::now()->format('Y_m_d_His').'_schema_'.$slug.'.php';

        if ($this->files->exists($path)) {
            throw new BranchException('migration_exists', "The migration {$path} already exists.", 409);
        }

        $down = $diff['destructive'] > 0 || $diff['down'] === []
            ? "        throw new RuntimeException('This migration drops a table, a column or a function, or changes a type: it cannot be reversed. Restore a backup instead.');"
            : '        DB::unprepared('.$this->export(implode(";\n", $diff['down']).';').');';

        $this->files->ensureDirectoryExists(dirname($path));
        $this->files->put($path, implode("\n", [
            '<?php',
            '',
            'use Illuminate\Database\Migrations\Migration;',
            'use Illuminate\Support\Facades\DB;',
            '',
            '/**',
            ' * Generated by `php artisan schema:diff --write` from the declarative schema files.',
            ' * Fingerprint of the diff: '.$diff['fingerprint'],
            ' * '.$diff['destructive'].' destructive, '.$diff['code'].' code, '.$diff['security'].' security change(s): read it before it runs.',
            ' */',
            'return new class extends Migration',
            '{',
            '    public function up(): void',
            '    {',
            '        // A function may name a table created further down.',
            "        DB::unprepared('set local check_function_bodies = off');",
            '        DB::unprepared('.$this->export(rtrim($diff['migration'])).');',
            '    }',
            '',
            '    public function down(): void',
            '    {',
            ...($diff['destructive'] > 0 || $diff['down'] === [] ? [] : ["        DB::unprepared('set local check_function_bodies = off');"]),
            $down,
            '    }',
            '};',
            '',
        ]));

        return $path;
    }

    /**
     * Every statement of every file, checked against the allow list before
     * anything is created in the cluster.
     *
     * @param  array<string, string>  $files
     * @return list<array{0: string, 1: int, 2: string}> file, position in the file, statement
     */
    private function guarded(array $files): array
    {
        $maxFiles = (int) $this->config->get('declarative.max_files', 2000);
        $maxBytes = (int) $this->config->get('declarative.max_bytes', 8 * 1024 * 1024);

        if ($files === []) {
            throw new BranchException('schema_files_missing', 'No schema file was given.', 422);
        }

        if (count($files) > $maxFiles || array_sum(array_map('strlen', $files)) > $maxBytes) {
            throw new BranchException('schema_files_too_large', "At most {$maxFiles} schema files and {$maxBytes} bytes.", 413);
        }

        ksort($files, SORT_STRING);
        $statements = [];
        $maxStatements = (int) $this->config->get('declarative.max_statements', 20000);

        foreach ($files as $path => $sql) {
            $path = (string) $path;

            if (preg_match(self::FILE_PATTERN, $path) !== 1 || str_contains($path, '..') || strlen($path) > 200) {
                throw new BranchException('statement_refused', 'A schema file has a name that is not a relative path ending in .sql.', 422);
            }

            foreach ($this->guard->statements($sql, $path) as $position => $statement) {
                $statements[] = [$path, $position + 1, $statement];
            }

            if (count($statements) > $maxStatements) {
                throw new BranchException('schema_files_too_large', "At most {$maxStatements} statements in the schema files.", 413);
            }
        }

        return $statements;
    }

    /**
     * PostgreSQL prints a CHECK it parsed from its own output with more
     * casts than the first time (`'a'::character varying` becomes
     * `('a'::character varying)::text`). A check that differs from the one
     * of the main database is therefore compared again: the definition of
     * the main database is added to the table of the disposable database
     * under another name, read back and dropped; when it reads like the
     * declared one, they are the same check.
     *
     * @param  SchemaSnapshot  $current
     * @param  SchemaSnapshot  $declared
     * @return SchemaSnapshot
     */
    private function sameChecks(Connection $connection, array $current, array $declared, float $deadline): array
    {
        $pdo = $connection->getPdo();
        // Through the connection: nested correctly whatever transaction is already open.
        $connection->beginTransaction();

        try {
            foreach ($declared['tables'] as $table => $definition) {
                foreach ($definition['constraints'] as $name => $constraint) {
                    $main = $current['tables'][$table]['constraints'][$name] ?? null;

                    if ($main === null || $main === $constraint || $main['type'] !== 'c' || $constraint['type'] !== 'c') {
                        continue;
                    }

                    $quoted = 'public."'.str_replace('"', '""', (string) $table).'"';
                    $this->bound($pdo, $deadline);
                    $pdo->exec('savepoint declarative_check');

                    try {
                        $pdo->exec("alter table {$quoted} add constraint declarative_check_probe ".$main['definition']);
                        $printed = $connection->selectOne(
                            "select pg_catalog.pg_get_constraintdef(oid) as definition from pg_catalog.pg_constraint where conname = 'declarative_check_probe' and conrelid = ?::regclass",
                            [$quoted],
                        );

                        if ($printed !== null && $printed->definition === $constraint['definition']) {
                            $declared['tables'][$table]['constraints'][$name] = $main;
                        }
                    } catch (Throwable) {
                        // Not the same check: it stays a difference.
                    }

                    $pdo->exec('rollback to savepoint declarative_check');
                }
            }
        } finally {
            $connection->rollBack();
        }

        return $declared;
    }

    /**
     * What the files may lean on without declaring it, read from the
     * catalogs of the main database: the other schemas with their functions
     * (`auth.uid()` in a policy), and the default privileges of the schema
     * `public` (a new table gets the same grants in both databases). Built
     * here from catalog output and quoted names, never from the files.
     *
     * @return list<array{0: string, 1: int, 2: string}> origin, position, statement
     */
    private function support(Connection $connection): array
    {
        $statements = [];
        $quote = static fn (string $name): string => '"'.str_replace('"', '""', $name).'"';
        $foreign = "n.nspname <> 'public' and n.nspname <> 'information_schema' and n.nspname not like 'pg\_%'";

        foreach ($connection->select("select n.nspname as name from pg_catalog.pg_namespace n where {$foreign} and not exists (select 1 from pg_catalog.pg_depend e where e.classid = 'pg_catalog.pg_namespace'::regclass and e.objid = n.oid and e.deptype = 'e') order by 1") as $row) {
            $statements[] = 'create schema if not exists '.$quote((string) $row->name);
        }

        foreach ($connection->select("select pg_catalog.pg_get_functiondef(p.oid) as definition from pg_catalog.pg_proc p join pg_catalog.pg_namespace n on n.oid = p.pronamespace where {$foreign} and p.prokind in ('f', 'p') and not exists (select 1 from pg_catalog.pg_depend e where e.classid = 'pg_catalog.pg_proc'::regclass and e.objid = p.oid and e.deptype = 'e') order by n.nspname, p.proname, p.oid") as $row) {
            $statements[] = (string) $row->definition;
        }

        foreach ($connection->select(<<<'SQL'
            select d.defaclobjtype as type, coalesce(r.rolname, 'public') as grantee, a.privilege_type as privilege
            from pg_catalog.pg_default_acl d
            join pg_catalog.pg_namespace n on n.oid = d.defaclnamespace
            cross join lateral pg_catalog.aclexplode(d.defaclacl) a
            left join pg_catalog.pg_roles r on r.oid = a.grantee
            join pg_catalog.pg_roles o on o.oid = d.defaclrole
            where n.nspname = 'public' and o.rolname = current_user and d.defaclobjtype in ('r', 'f') and a.grantee <> d.defaclrole
            order by 1, 2, 3
            SQL) as $row) {
            if (preg_match('/^[A-Z]+$/', (string) $row->privilege) === 1) {
                $statements[] = 'alter default privileges in schema public grant '.strtolower((string) $row->privilege)
                    .' on '.($row->type === 'f' ? 'functions' : 'tables').' to '.($row->grantee === 'public' ? 'public' : $quote((string) $row->grantee));
            }
        }

        return array_map(static fn (string $statement, int $index): array => ['(the other schemas of the main database)', $index + 1, $statement], $statements, array_keys($statements));
    }

    /**
     * The schema the files describe, read from the disposable database: what
     * the files lean on, then the files, are run there in ONE transaction,
     * the catalogs are read inside it, and it is rolled back. Nothing a file
     * did is ever committed, and the whole is bounded: see bound() and run().
     *
     * @param  list<array{0: string, 1: int, 2: string}>  $support
     * @param  list<array{0: string, 1: int, 2: string}>  $statements
     * @param  SchemaSnapshot  $current
     * @return SchemaSnapshot
     */
    private function declared(Connection $connection, array $support, array $statements, array $current): array
    {
        $deadline = microtime(true) + (int) $this->config->get('declarative.timeout_ms', 120000) / 1000;
        $pdo = $connection->getPdo();
        // Through the connection: nested correctly whatever transaction is already open.
        $connection->beginTransaction();

        try {
            $this->run($pdo, $support, $deadline, false);
            $this->run($pdo, $statements, $deadline, true);
            $this->bound($pdo, $deadline);

            return $this->sameChecks($connection, $current, $this->schema->snapshot($connection), $deadline);
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * Sets the limits of the session again, for the statement that follows.
     * Done before EVERY statement: a function a file defined, evaluated by a
     * partition bound, a default or an index, may have changed them
     * (`set_config`). The statement gets what is left of the time of the
     * whole load, at most branches.statement_timeout_ms.
     *
     * @throws BranchException `schema_timeout` when the time of the whole load is over
     */
    private function bound(PDO $pdo, float $deadline): void
    {
        $left = (int) floor(($deadline - microtime(true)) * 1000);

        if ($left <= 0) {
            throw new BranchException('schema_timeout', 'Loading the schema files took too long (SCHEMA_TIMEOUT_MS): nothing was changed.', 422);
        }

        $pdo->exec(sprintf(
            "set standard_conforming_strings = on; set check_function_bodies = off; set lock_timeout = '%dms'; set statement_timeout = '%dms'",
            max(1, min($left, (int) $this->config->get('branches.lock_timeout_ms', 5000))),
            max(1, min($left, (int) $this->config->get('branches.statement_timeout_ms', 60000))),
        ));
    }

    /**
     * Runs the statements in the transaction of the disposable database. A
     * statement that names something a later file defines is tried again
     * once the others ran, until a whole round changes nothing, for at most
     * declarative.max_rounds rounds. A statement that ran out of time is not
     * tried again: the load stops there.
     *
     * @param  list<array{0: string, 1: int, 2: string}>  $statements
     * @param  bool  $fromFiles  false for what this class wrote itself (no round limit)
     *
     * @throws BranchException
     */
    private function run(PDO $pdo, array $statements, float $deadline, bool $fromFiles): void
    {
        $pending = $statements;
        $rounds = (int) $this->config->get('declarative.max_rounds', 100);

        for ($round = 1; $pending !== []; $round++) {
            $failed = [];
            $error = null;

            foreach ($pending as $entry) {
                $this->bound($pdo, $deadline);
                $pdo->exec('savepoint declarative');

                try {
                    $pdo->exec($entry[2]);
                    $pdo->exec('release savepoint declarative');
                } catch (Throwable $e) {
                    if (in_array($this->state($e), self::TIMEOUT_STATES, true)) {
                        $this->report($entry, $e);

                        throw new BranchException('schema_timeout', "Schema file {$entry[0]}, statement {$entry[1]}: the statement ran out of time (SQLSTATE {$this->state($e)}).", 422);
                    }

                    $pdo->exec('rollback to savepoint declarative');
                    $failed[] = $entry;
                    $error ??= [$entry, $e];
                }
            }

            if ($error !== null && (count($failed) === count($pending) || ($fromFiles && $round >= $rounds))) {
                [$entry, $e] = $error;
                $this->report($entry, $e);

                throw count($failed) === count($pending)
                    ? new BranchException('schema_invalid', "Schema file {$entry[0]}, statement {$entry[1]}: the statement failed (SQLSTATE {$this->state($e)}).", 422)
                    : new BranchException('schema_too_many_rounds', "Schema file {$entry[0]}, statement {$entry[1]}: still failing after {$rounds} rounds (SCHEMA_MAX_ROUNDS; SQLSTATE {$this->state($e)}).", 422);
            }

            $pending = $failed;
        }
    }

    /** The SQLSTATE of a failure: five characters, nothing a file wrote. */
    private function state(Throwable $e): string
    {
        $code = (string) $e->getCode();

        return preg_match('/^[0-9A-Z]{5}\z/', $code) === 1 ? $code : 'unknown';
    }

    /**
     * The text of the error of PostgreSQL goes to the log only: it may quote
     * whatever a function of the files raised or read.
     *
     * @param  array{0: string, 1: int, 2: string}  $entry
     */
    private function report(array $entry, Throwable $e): void
    {
        $message = preg_match('/ERROR:\s*(.+)/', $e->getMessage(), $match) === 1 ? $match[1] : $e->getMessage();

        logger()->warning('A statement of the declarative schema files failed in the disposable database.', [
            'file' => $entry[0],
            'statement' => $entry[1],
            'sqlstate' => $this->state($e),
            'error' => mb_substr($this->oneLine(trim($message)), 0, 500),
        ]);
    }

    /**
     * The snapshot without the tables and the functions the files do not
     * declare: comparing with it never drops them.
     *
     * @param  SchemaSnapshot  $snapshot
     * @param  SchemaSnapshot  $declared
     * @return SchemaSnapshot
     */
    private function declaredOnly(array $snapshot, array $declared): array
    {
        return [
            'tables' => array_intersect_key($snapshot['tables'], $declared['tables']),
            'functions' => array_intersect_key($snapshot['functions'], $declared['functions']),
            'routines' => array_intersect_key($snapshot['routines'], $declared['functions']),
        ];
    }

    /**
     * @param  list<list<string>>  $groups  the statements of each change
     */
    private function render(array $groups, string $between = ''): string
    {
        return implode($between, array_map(
            static fn (array $statements): string => implode('', array_map(static fn (string $statement): string => rtrim($statement).";\n", $statements)),
            $groups,
        ));
    }

    /** A file name that is safe everywhere, and still unique when the name of the table is unusual. */
    private function fileName(string $table): string
    {
        return preg_match('/^[a-z0-9_]{1,80}$/', $table) === 1
            ? $table
            : trim(substr((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($table)), 0, 60), '_').'-'.substr(sha1($table), 0, 8);
    }

    private function oneLine(string $text): string
    {
        return (string) preg_replace('/[\r\n]+/', ' ', $text);
    }

    private function export(string $sql): string
    {
        return var_export($sql, true);
    }
}
