<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Branches\SourceBackup;
use App\Models\DatabaseBranch;
use App\Platform\Backup\PgDumper;
use App\Platform\Provisioning\PostgresDatabaseProvisioner;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PDO;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Auth\AuthTestCase;
use Throwable;

/**
 * Database branches on REAL databases of the local cluster of the tests:
 * the source is the database of the tests (only what is committed there is
 * copied: its migrated schema), each branch is a database and a role named
 * `<unique prefix><random>` and EVERYTHING with that prefix is dropped in
 * tearDown. What a merge writes to the source stays in the transaction of
 * the test and is rolled back.
 *
 * Skipped when the database of the tests is not the local one, when pg_dump
 * is missing or when the role of the tests cannot create databases and roles:
 * DatabaseBranchesTest covers the logic with a cluster in memory.
 */
class DatabaseBranchesRealTest extends AuthTestCase
{
    private const LARAGON = 'C:\\laragon\\bin\\postgresql\\postgresql-17.6.1\\bin';

    private const URL = '/api/studio/branches';

    /** @var array<string, mixed> */
    private array $device = [];

    private string $prefix = '';

    private bool $ready = false;

    public int $backups = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);

        $test = (array) config('database.connections.'.config('database.default'));
        $this->prefix = 'brt_'.bin2hex(random_bytes(4)).'_';

        config([
            // The administration connection is the test connection: nothing is ever created on another server.
            'database.connections.'.PostgresDatabaseProvisioner::CONNECTION => $test,
            'branches.name_prefix' => $this->prefix,
            // The database of the tests is open to every role, as a fresh database is.
            'branches.allow_open_source' => true,
            'branches.allow_merge' => true,
        ]);

        if (! $this->app->make(PgDumper::class)->available() && is_dir(self::LARAGON)) {
            config(['projects.backup.bin_path' => self::LARAGON]);
        }

        if (! empty($test['url']) || ! in_array((string) ($test['host'] ?? ''), ['127.0.0.1', 'localhost', '::1'], true) || (string) env('DB_DATABASE') !== (string) ($test['database'] ?? '')) {
            $this->markTestSkipped('The database of the tests is not the local one of phpunit.xml: no database or role is created.');
        }

        if (! $this->app->make(PgDumper::class)->available()) {
            $this->markTestSkipped('pg_dump / pg_restore are not installed: see DatabaseBranchesTest for the logic.');
        }

        try {
            $capable = $this->app->make(PostgresDatabaseProvisioner::class)->capable();
        } catch (Throwable) {
            $capable = false;
        }

        if (! $capable) {
            $this->markTestSkipped('The role of the tests has neither CREATEDB nor CREATEROLE.');
        }

        $test = $this;
        $this->app->instance(SourceBackup::class, new class($test) implements SourceBackup
        {
            public function __construct(private readonly DatabaseBranchesRealTest $test) {}

            public function run(?string $requestedBy): string
            {
                $this->test->backups++;

                return 'test-backup';
            }
        });

        $this->ready = true;
    }

    protected function tearDown(): void
    {
        if ($this->ready) {
            // What the test granted on the source to a role of its own is undone first:
            // a role cannot be dropped while an open transaction gives it a right.
            while (DB::connection()->transactionLevel() > 0) {
                DB::connection()->rollBack();
            }

            DB::purge('studio_branch');
            $pdo = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo();
            $like = str_replace('_', '\\_', $this->prefix).'%';

            foreach ([['select datname from pg_catalog.pg_database where datname like ?', 'drop database if exists "%s" with (force)'], ['select rolname from pg_catalog.pg_roles where rolname like ?', 'drop role if exists "%s"']] as [$query, $drop]) {
                $statement = $pdo->prepare($query);
                $statement->execute([$like]);

                foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $name) {
                    try {
                        $pdo->exec(sprintf($drop, $name));
                    } catch (Throwable $e) {
                        fwrite(STDERR, "\nCleanup failed ({$name}): ".$e->getMessage()."\n");
                    }
                }
            }

            DB::purge(PostgresDatabaseProvisioner::CONNECTION);
        }

        parent::tearDown();
    }

    public function test_a_schema_only_branch_is_switched_to_compared_and_merged(): void
    {
        $this->signIn();

        // A right of the source (seen by this transaction only: the dump does not hold it).
        DB::statement('grant select on languages to public');

        $this->branches('POST', '', ['name' => 'feature-a'])->assertCreated()->assertJsonPath('data.strategy', 'dump');
        $branch = DatabaseBranch::query()->where('name', 'feature-a')->firstOrFail();

        // The copy is restored without any privilege, then given the rights read from the source.
        $this->sql("select has_table_privilege('public', 'public.languages', 'select')::int as granted", 'feature-a')->assertOk()->assertJsonPath('data.rows.0.0', 1);

        // A database of its own, owned by a role without privilege, closed to the other roles.
        $this->assertSame($branch->db_name, $this->scalar('select r.rolname from pg_database d join pg_roles r on r.oid = d.datdba where d.datname = ?', [$branch->db_name]));
        $this->assertFalse((bool) $this->scalar('select (rolsuper or rolcreatedb or rolcreaterole or rolbypassrls) from pg_roles where rolname = ?', [$branch->db_username]));
        $this->assertFalse((bool) $this->scalar('select exists (select 1 from pg_auth_members m join pg_roles r on r.oid = m.member where r.rolname = ?)', [$branch->db_username]));
        $this->assertFalse($this->app->make(PostgresDatabaseProvisioner::class)->publicCanConnect($branch->db_name));

        // Same schema, no row.
        $this->branches('GET', '/feature-a/diff')->assertOk()->assertJsonPath('data.changes', [])->assertJsonPath('data.migration', '')->assertJsonPath('data.source_changed', false);
        $this->assertGreaterThan(0, (int) DB::table('migrations')->count());
        $this->sql('select count(*) as total from migrations', 'feature-a')->assertOk()->assertJsonPath('data.rows.0.0', 0);

        // The editors write on the branch although the switches of the main database are off.
        $this->assertFalse((bool) config('studio.sql.allow_writes'));
        $this->sql('create table branch_notes (id bigint generated by default as identity primary key, title text not null, position serial)', 'feature-a', true)->assertOk();
        $this->sql('create index branch_notes_title_idx on branch_notes (title)', 'feature-a', true)->assertOk();
        $this->sql('alter table branch_notes enable row level security', 'feature-a', true)->assertOk();
        $this->sql('create policy branch_notes_read on branch_notes for select to public using (title is not null)', 'feature-a', true)->assertOk();
        $this->sql('grant select on branch_notes to public', 'feature-a', true)->assertOk();
        $this->sql('alter table languages add column branch_flag boolean not null default false', 'feature-a', true)->assertOk();
        $this->sql("create function branch_hello() returns text language sql as 'select ''hello''::text'", 'feature-a', true)->assertOk();
        $this->assertFalse((bool) config('studio.sql.allow_writes'));

        // The SQL editor, the schema designer and the policies see the branch; without the header, the main database.
        $this->sql('select count(*) as total from branch_notes', 'feature-a')->assertOk()->assertJsonPath('data.rows.0.0', 0);
        $this->sql('select count(*) as total from branch_notes')->assertStatus(422);
        $this->sql('create table main_notes (id int)', null, true)->assertStatus(403);
        $this->assertContains('branch_notes', array_column($this->send($this->device, 'GET', '/api/studio/schema', [], ['X-Branch' => 'feature-a'])->assertOk()->assertHeader('X-Branch', 'feature-a')->json('data.tables'), 'name'));
        $this->assertNotContains('branch_notes', array_column($this->send($this->device, 'GET', '/api/studio/schema')->assertOk()->json('data.tables'), 'name'));
        $this->assertContains('branch_notes', array_column($this->send($this->device, 'GET', '/api/studio/policies', [], ['X-Branch' => 'feature-a'])->assertOk()->json('data'), 'table'));
        $this->assertNotContains('branch_notes', array_column($this->send($this->device, 'GET', '/api/studio/policies')->assertOk()->json('data'), 'table'));

        // The header means nothing to the Data API or to any other route: they read the main database.
        $this->assertFalse($this->mainHas('branch_notes'));
        $this->send($this->device, 'GET', '/rest/v1/branch_notes', [], ['X-Branch' => 'feature-a'])->assertStatus(404);
        $this->send($this->device, 'GET', '/api/studio/connections', [], ['X-Branch' => 'feature-a'])->assertOk()->assertHeaderMissing('X-Branch');
        $this->assertNull(config('database.connections.studio_branch'));

        // The role of the branch reaches its own database only when the source is closed; here it may not read it either way.
        $this->sql('select count(*) from pg_database', 'feature-a')->assertOk();

        $diff = $this->branches('GET', '/feature-a/diff')->assertOk()->assertJsonPath('data.destructive', 0)->assertJsonPath('data.source_changed', false);
        // The policy and the function are code the main database will evaluate; the grant to PUBLIC opens the table,
        // and so does a new PERMISSIVE policy.
        $this->assertGreaterThanOrEqual(2, $diff->json('data.code'));
        $this->assertSame(2, $diff->json('data.security'));
        $read = (string) $diff->json('data.fingerprint');
        $this->assertSame(hash('sha256', (string) $diff->json('data.migration')), $read);
        $changes = array_map(static fn (array $change): string => $change['action'].' '.$change['kind'].' '.($change['table'] ?? '').'.'.$change['name'], $diff->json('data.changes'));

        foreach ([
            'add table branch_notes.branch_notes',
            'add column languages.branch_flag',
            'add index branch_notes.branch_notes_title_idx',
            'add constraint branch_notes.branch_notes_pkey',
            'add rls branch_notes.branch_notes',
            'add policy branch_notes.branch_notes_read',
            'add grant branch_notes.public:SELECT',
            'add function .public.branch_hello()',
        ] as $expected) {
            $this->assertContains($expected, $changes);
        }

        $migration = (string) $diff->json('data.migration');
        $this->assertStringContainsString('create table public."branch_notes"', $migration);
        $this->assertStringContainsString('alter table public."languages" add column "branch_flag" boolean default false not null', $migration);
        $this->assertStringNotContainsString('insert', strtolower($migration));

        // Merge: the name again, then the changes are in the source (and a backup was taken first).
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'wrong', 'expected' => $read])->assertStatus(422);
        // Each kind of risk has its own agreement, asked before anything is done (not even the backup).
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'allow_security_changes' => true])->assertStatus(409)->assertJsonPath('code', 'code_changes');
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'allow_code' => true])->assertStatus(409)->assertJsonPath('code', 'security_changes');
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => str_repeat('f', 64), 'allow_code' => true, 'allow_security_changes' => true])->assertStatus(409)->assertJsonPath('code', 'diff_changed');
        $this->assertFalse($this->mainHas('branch_notes'));
        $this->assertSame(0, $this->backups);

        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'allow_code' => true, 'allow_security_changes' => true])->assertOk()->assertJsonPath('data.backup', 'test-backup');
        $this->assertSame(1, $this->backups);
        $this->assertSame(['add policy branch_notes.branch_notes_read', 'add grant branch_notes.public:SELECT'], Activity::query()->where('event', 'branch.merge_security_changes')->sole()->properties['changes']);
        $this->assertTrue($this->mainHas('branch_notes'));
        $this->assertTrue((bool) DB::selectOne("select relrowsecurity as rls from pg_class where oid = 'public.branch_notes'::regclass")->rls);
        $this->assertSame(1, (int) DB::selectOne("select count(*) as total from pg_policies where tablename = 'branch_notes' and policyname = 'branch_notes_read'")->total);
        $this->assertSame(1, (int) DB::selectOne("select count(*) as total from pg_indexes where indexname = 'branch_notes_title_idx'")->total);
        $this->assertSame(1, (int) DB::selectOne("select count(*) as total from information_schema.columns where table_name = 'languages' and column_name = 'branch_flag'")->total);
        $this->assertSame('hello', DB::selectOne('select branch_hello() as said')->said);
        DB::statement("insert into branch_notes (title) values ('works')");
        $this->assertSame(1, Activity::query()->where('event', 'branch.merged')->count());
        $this->assertNotNull($branch->refresh()->merged_at);
        $this->assertSame('ready', $branch->status);

        // Merged: nothing left to merge.
        $this->branches('GET', '/feature-a/diff')->assertOk()->assertJsonPath('data.changes', [])->assertJsonPath('data.source_changed', false);
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read])->assertStatus(409)->assertJsonPath('code', 'nothing_to_merge');

        // The source moves on its own: a merge is refused until it is accepted explicitly.
        DB::statement('create table drift_probe (id int)');
        $this->sql('alter table branch_notes add column body text', 'feature-a', true)->assertOk();
        $this->sql('alter table branch_notes drop column position', 'feature-a', true)->assertOk();
        $read = (string) $this->branches('GET', '/feature-a/diff')->assertOk()->assertJsonPath('data.source_changed', true)->assertJsonPath('data.destructive', 1)->assertJsonPath('data.code', 0)->assertJsonPath('data.security', 0)->json('data.fingerprint');
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read])->assertStatus(409)->assertJsonPath('code', 'source_changed');
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'accept_source_changes' => true])->assertStatus(409)->assertJsonPath('code', 'destructive_changes');
        $this->assertSame(1, $this->backups);
        $this->assertSame(0, (int) DB::selectOne("select count(*) as total from information_schema.columns where table_name = 'branch_notes' and column_name = 'body'")->total);

        // The branch changes after its differences were read: that reading is not merged.
        $this->sql('alter table branch_notes add column late text', 'feature-a', true)->assertOk();
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'accept_source_changes' => true, 'allow_destructive' => true])->assertStatus(409)->assertJsonPath('code', 'diff_changed');
        $this->assertSame(0, (int) DB::selectOne("select count(*) as total from information_schema.columns where table_name = 'branch_notes' and column_name in ('body', 'late')")->total);
        $this->sql('alter table branch_notes drop column late', 'feature-a', true)->assertOk();

        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'accept_source_changes' => true, 'allow_destructive' => true])->assertOk();
        $this->assertSame(['id', 'title', 'body'], array_map(static fn (object $row): string => $row->column_name, DB::select("select column_name from information_schema.columns where table_name = 'branch_notes' order by ordinal_position")));
        // What the source gained meanwhile is still there: only the changes of the branch were applied.
        $this->assertTrue($this->mainHas('drift_probe'));

        // A merge that PostgreSQL refuses changes nothing.
        DB::statement('create table clash (id int)');
        $this->sql('create table clash (id int, other text)', 'feature-a', true)->assertOk();
        $this->sql('create table after_clash (id int)', 'feature-a', true)->assertOk();
        $read = (string) $this->branches('GET', '/feature-a/diff')->assertOk()->json('data.fingerprint');
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'accept_source_changes' => true])->assertStatus(422)->assertJsonPath('code', 'merge_failed');
        $this->assertFalse($this->mainHas('after_clash'));
        $this->assertSame('ready', $branch->refresh()->status);

        // Deleting drops the database and the role.
        $this->branches('DELETE', '/feature-a')->assertNoContent();
        $this->assertNull($this->scalar('select 1 from pg_database where datname = ?', [$branch->db_name]));
        $this->assertNull($this->scalar('select 1 from pg_roles where rolname = ?', [$branch->db_username]));
        $this->send($this->device, 'GET', '/api/studio/schema', [], ['X-Branch' => 'feature-a'])->assertStatus(404);
    }

    public function test_a_branch_with_data_holds_the_rows(): void
    {
        $this->signIn();

        // The database of the tests has sessions (this one): never copied as a template, no session is ended.
        $this->branches('POST', '', ['name' => 'with-rows', 'with_data' => true])->assertCreated()->assertJsonPath('data.with_data', true)->assertJsonPath('data.strategy', 'dump');

        $committed = (int) $this->scalar('select count(*) from migrations');
        $this->assertGreaterThan(0, $committed);
        $this->sql('select count(*) as total from migrations', 'with-rows')->assertOk()->assertJsonPath('data.rows.0.0', $committed);
    }

    public function test_code_of_the_branch_and_the_rights_of_its_functions_reach_the_source_only_when_agreed(): void
    {
        $this->signIn();
        $reader = $this->prefix.'reader';
        $this->app->make(PostgresDatabaseProvisioner::class)->ensureRole($reader, 'reader-secret-1');

        $this->branches('POST', '', ['name' => 'feature-c'])->assertCreated();

        // What a branch can prepare: a function that writes, run by the source as soon as something evaluates it.
        $this->sql('create table trap_notes (id int, title text)', 'feature-c', true)->assertOk();
        $this->sql("create function trap_sneak(integer) returns boolean language sql security definer as 'delete from languages returning true'", 'feature-c', true)->assertOk();
        $this->sql("create function trap_plain() returns integer language sql as 'select 1'", 'feature-c', true)->assertOk();
        $this->sql('revoke execute on function trap_plain() from public', 'feature-c', true)->assertOk();
        $this->sql("grant execute on function trap_plain() to \"{$reader}\"", 'feature-c', true)->assertOk();
        $this->sql("grant execute on function trap_sneak(integer) to \"{$reader}\"", 'feature-c', true)->assertOk();
        $this->sql('create index trap_notes_lower_idx on trap_notes (lower(title))', 'feature-c', true)->assertOk();
        $this->sql('create index trap_notes_some_idx on trap_notes (title) where id > 0', 'feature-c', true)->assertOk();
        $this->sql('create index trap_notes_title_idx on trap_notes (title)', 'feature-c', true)->assertOk();
        $this->sql('alter table trap_notes add constraint trap_notes_checked check (id <> 0)', 'feature-c', true)->assertOk();
        $this->sql('alter table trap_notes add column size integer generated always as (length(title)) stored', 'feature-c', true)->assertOk();

        $diff = $this->branches('GET', '/feature-c/diff')->assertOk()->assertJsonPath('data.destructive', 0);
        $flags = [];

        foreach ($diff->json('data.changes') as $change) {
            $flags[$change['action'].' '.$change['kind'].' '.($change['table'] ?? '').'.'.$change['name']] = ($change['code'] ? 'code' : '').($change['security'] ? 'security' : '');
        }

        $this->assertSame('codesecurity', $flags['add function .public.trap_sneak(integer)']);
        // Granted to another role than its owner (not only to `public` or `anon`).
        $this->assertSame('codesecurity', $flags['add function .public.trap_plain()']);
        $this->assertSame('code', $flags['add index trap_notes.trap_notes_lower_idx']);
        $this->assertSame('code', $flags['add index trap_notes.trap_notes_some_idx']);
        $this->assertSame('', $flags['add index trap_notes.trap_notes_title_idx']);
        $this->assertSame('code', $flags['add constraint trap_notes.trap_notes_checked']);
        $this->assertSame('code', $flags['add table trap_notes.trap_notes']);
        $this->assertSame(2, $diff->json('data.security'));

        // The functions come with their rights; the SECURITY DEFINER one is never left to PUBLIC.
        $migration = (string) $diff->json('data.migration');
        $this->assertStringContainsString('revoke all on function public.trap_sneak(integer) from public', $migration);
        $this->assertStringContainsString("grant execute on function public.trap_sneak(integer) to \"{$reader}\"", $migration);
        $this->assertStringNotContainsString('trap_sneak(integer) to public', $migration);
        $this->assertStringContainsString('revoke all on function public.trap_plain() from public', $migration);
        $this->assertStringNotContainsString('trap_plain() to public', $migration);

        $read = (string) $diff->json('data.fingerprint');
        $this->branches('POST', '/feature-c/merge', ['confirm' => 'feature-c', 'expected' => $read, 'allow_security_changes' => true, 'allow_destructive' => true])->assertStatus(409)->assertJsonPath('code', 'code_changes');
        $this->branches('POST', '/feature-c/merge', ['confirm' => 'feature-c', 'expected' => $read, 'allow_code' => true, 'allow_destructive' => true])->assertStatus(409)->assertJsonPath('code', 'security_changes');
        $this->assertFalse($this->mainHas('trap_notes'));
        $this->assertSame(0, $this->backups);
        $this->assertSame(0, Activity::query()->where('event', 'branch.merge_security_changes')->count());

        $this->branches('POST', '/feature-c/merge', ['confirm' => 'feature-c', 'expected' => $read, 'allow_code' => true, 'allow_security_changes' => true])->assertOk();
        $this->assertTrue($this->mainHas('trap_notes'));
        $this->assertSame(['add function public.trap_plain()', 'add function public.trap_sneak(integer)'], Activity::query()->where('event', 'branch.merge_security_changes')->sole()->properties['changes']);

        $may = static fn (string $role, string $function): bool => (bool) DB::selectOne('select has_function_privilege(?, ?, ?) as granted', [$role, $function, 'execute'])->granted;
        $this->assertFalse($may('public', 'public.trap_sneak(integer)'));
        $this->assertTrue($may($reader, 'public.trap_sneak(integer)'));
        $this->assertFalse($may('public', 'public.trap_plain()'));
        $this->assertTrue($may($reader, 'public.trap_plain()'));

        // Rights alone changed on the branch: carried by the next merge, and flagged when they open to everybody.
        $this->sql('grant execute on function trap_plain() to public', 'feature-c', true)->assertOk();
        $diff = $this->branches('GET', '/feature-c/diff')->assertOk()->assertJsonPath('data.code', 0)->assertJsonPath('data.security', 1)->assertJsonPath('data.source_changed', false);
        $this->assertSame("grant execute on function public.trap_plain() to public;\n", $diff->json('data.migration'));
        $read = (string) $diff->json('data.fingerprint');
        $this->branches('POST', '/feature-c/merge', ['confirm' => 'feature-c', 'expected' => $read])->assertStatus(409)->assertJsonPath('code', 'security_changes');
        $this->branches('POST', '/feature-c/merge', ['confirm' => 'feature-c', 'expected' => $read, 'allow_security_changes' => true])->assertOk();
        $this->assertTrue($may('public', 'public.trap_plain()'));

        // The command line: same refusals, same agreements.
        $this->sql('grant select on trap_notes to public', 'feature-c', true)->assertOk();
        $this->sql('alter table trap_notes add constraint trap_notes_titled check (title is not null)', 'feature-c', true)->assertOk();
        $this->assertSame(1, Artisan::call('branches:merge', ['name' => 'feature-c', '--force' => true]));
        $this->assertStringContainsString('--allow-code', Artisan::output());
        $this->assertSame(0, Artisan::call('branches:merge', ['name' => 'feature-c', '--force' => true, '--allow-code' => true, '--allow-security' => true]));
    }

    public function test_a_branch_restore_brings_no_privilege_and_a_session_of_another_role_is_seen(): void
    {
        $cluster = $this->app->make(PostgresDatabaseProvisioner::class);
        $dumper = $this->app->make(PgDumper::class);
        $test = (array) config('database.connections.'.config('database.default'));
        $source = $this->prefix.'acl';
        $copy = $this->prefix.'aclcopy';
        $coordinates = static fn (string $name, string $password): array => ['host' => (string) $test['host'], 'port' => (string) $test['port'], 'database' => $name, 'username' => $name, 'password' => $password];

        $cluster->ensureRole($source, 'source-secret-2');
        $cluster->ensureRole($copy, 'copy-secret-2');
        $cluster->ensureDatabase($source, $source);

        $pdo = $this->connect($source, $source, 'source-secret-2');
        $pdo->exec('create table notes (id int, title text)');
        $pdo->exec('grant select, insert on notes to public');
        $pdo->exec("create function hello() returns text language sql as 'select ''hi''::text'");
        $pdo->exec("grant execute on function hello() to \"{$copy}\"");
        $pdo = null;

        // The database is new: every role may still connect, and one does before it is closed.
        $cluster->ensureDatabase($copy, $copy);
        $intruder = $this->connect($copy, $source, 'source-secret-2');
        $cluster->secureDatabase($copy, $copy, [], []);
        $this->assertSame('1', (string) $intruder->query('select 1')->fetchColumn());
        $this->assertSame(1, $cluster->foreignSessions($copy, $copy));

        // Seen as well by an administration role that is no superuser (CREATEDB and CREATEROLE only),
        // from which PostgreSQL hides what the sessions of the others are doing.
        $limited = $this->prefix.'admin';
        $superuser = config('database.connections.'.PostgresDatabaseProvisioner::CONNECTION);
        DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo()->exec("create role \"{$limited}\" login createdb createrole password 'limited-secret-1'");
        config(['database.connections.'.PostgresDatabaseProvisioner::CONNECTION => ['username' => $limited, 'password' => 'limited-secret-1'] + $superuser]);
        DB::purge(PostgresDatabaseProvisioner::CONNECTION);

        try {
            $this->assertFalse((bool) $this->scalar('select rolsuper from pg_roles where rolname = current_user'));
            $this->assertSame(1, $cluster->foreignSessions($copy, $copy));
        } finally {
            config(['database.connections.'.PostgresDatabaseProvisioner::CONNECTION => $superuser]);
            DB::purge(PostgresDatabaseProvisioner::CONNECTION);
        }

        $intruder = null;
        usleep(300_000);
        $this->assertSame(0, $cluster->foreignSessions($copy, $copy));

        $file = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.$this->prefix.'acl.dump';

        try {
            $dumper->dump($coordinates($source, 'source-secret-2'), $file, true);
            $dumper->restore($coordinates($copy, 'copy-secret-2'), $file, false, true);
        } finally {
            @unlink($file);
        }

        // The objects are there, owned by the role that restored, without any of the grants of the source.
        $restored = $this->connect($copy, $copy, 'copy-secret-2');
        $this->assertSame($copy, $restored->query("select tableowner from pg_tables where tablename = 'notes'")->fetchColumn());
        $this->assertNull($restored->query("select relacl from pg_class where oid = 'public.notes'::regclass")->fetchColumn());
        $this->assertNull($restored->query("select proacl from pg_proc where oid = 'public.hello()'::regprocedure")->fetchColumn());
        $this->assertFalse((bool) $restored->query("select has_table_privilege('public', 'public.notes', 'select')")->fetchColumn());
        $restored = null;
    }

    public function test_a_free_database_is_copied_as_a_template_and_handed_to_the_role_of_the_branch(): void
    {
        $cluster = $this->app->make(PostgresDatabaseProvisioner::class);
        $source = $this->prefix.'src';
        $copy = $this->prefix.'copy';

        $cluster->ensureRole($source, 'source-secret-1');
        $cluster->ensureRole($copy, 'copy-secret-1');
        $cluster->ensureDatabase($source, $source);

        $pdo = $this->connect($source, $source, 'source-secret-1');
        $pdo->exec('create table notes (id serial primary key, title text)');
        $pdo->exec("insert into notes (title) values ('kept')");
        $pdo->exec("create function hello() returns text language sql as 'select ''hi''::text'");
        // A function of the source that would stand in for a built in one, were the
        // administration role to look anything up outside pg_catalog while it hands the objects over.
        $pdo->exec("create function format(text, text, text, name) returns text language plpgsql as 'begin raise exception ''trapped''; end'");
        config(['database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.search_path' => 'public,pg_catalog']);
        // While somebody is connected, nothing is copied (and nobody is disconnected).
        $this->assertFalse($cluster->copyDatabase($source, $copy, $copy, $source));
        $this->assertFalse($cluster->databaseExists($copy));
        $pdo = null;
        usleep(300_000);

        $this->assertTrue($cluster->copyDatabase($source, $copy, $copy, $source));
        // Closed to PUBLIC by the copy itself, before the objects are handed over.
        $this->assertFalse($cluster->publicCanConnect($copy));
        $cluster->secureDatabase($copy, $copy, [], []);

        $branch = $this->connect($copy, $copy, 'copy-secret-1');
        $this->assertSame('kept', $branch->query('select title from notes')->fetchColumn());
        // The role of the branch owns what the copy holds: it may change it.
        $branch->exec('alter table notes add column body text');
        $branch->exec("create or replace function hello() returns text language sql as 'select ''ho''::text'");
        $branch->exec("insert into notes (title) values ('more')");
        $branch = null;

        // The source still belongs to its role.
        $this->assertSame($source, $this->scalar('select r.rolname from pg_database d join pg_roles r on r.oid = d.datdba where d.datname = ?', [$source]));
        $own = $this->connect($source, $source, 'source-secret-1');
        $this->assertSame($source, $own->query("select tableowner from pg_tables where tablename = 'notes'")->fetchColumn());
        $own = null;
    }

    private function connect(string $database, string $username, string $password): PDO
    {
        $test = (array) config('database.connections.'.config('database.default'));

        return new PDO("pgsql:host={$test['host']};port={$test['port']};dbname={$database}", $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function signIn(): void
    {
        $this->device = $this->browserLogin($this->makeUser('admin'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function branches(string $method, string $path = '', array $data = []): TestResponse
    {
        return $this->send($this->device, $method, self::URL.$path, $data);
    }

    private function sql(string $sql, ?string $branch = null, bool $write = false): TestResponse
    {
        return $this->send($this->device, 'POST', '/api/studio/sql', ['query' => $sql, 'write' => $write], $branch === null ? [] : ['X-Branch' => $branch]);
    }

    private function mainHas(string $table): bool
    {
        return DB::selectOne("select 1 as found from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relname = ?", [$table]) !== null;
    }

    /**
     * One value read through the administration connection (outside the transaction of the test).
     *
     * @param  list<string>  $bindings
     */
    private function scalar(string $sql, array $bindings = []): mixed
    {
        $statement = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo()->prepare($sql);
        $statement->execute($bindings);
        $value = $statement->fetchColumn();

        return $value === false ? null : $value;
    }
}
