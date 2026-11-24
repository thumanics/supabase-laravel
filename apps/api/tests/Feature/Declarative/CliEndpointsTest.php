<?php

declare(strict_types=1);

namespace Tests\Feature\Declarative;

use App\Branches\BranchConnection;
use App\Branches\BranchException;
use App\Branches\BranchManager;
use App\Branches\BranchSchema;
use App\Branches\SourceBackup;
use App\Console\Commands\SchemaDiff;
use App\Declarative\DeclarativeSchema;
use App\Declarative\StatementGuard;
use App\Models\AccessToken;
use App\Models\DatabaseBranch;
use App\Models\User;
use App\Platform\Backup\DatabaseDumper;
use App\Platform\Provisioning\DatabaseProvisioner;
use App\Platform\Provisioning\PostgresDatabaseProvisioner;
use App\Services\OAuth\OAuthMetadata;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Feature\Platform\Support\FakeDatabaseDumper;
use Tests\Feature\Platform\Support\FakeDatabaseProvisioner;

/**
 * The endpoints of the CLI (/api/cli/v1) with a cluster in memory: who
 * reaches what, with which scope, and what is refused before any database
 * is created. DeclarativeSchemaRealTest runs the diff and the push on real
 * disposable databases.
 */
class CliEndpointsTest extends AuthTestCase
{
    private const URL = '/api/cli/v1';

    private FakeDatabaseProvisioner $cluster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->cluster = new FakeDatabaseProvisioner;
        $this->app->instance(DatabaseProvisioner::class, $this->cluster);
        $this->app->instance(DatabaseDumper::class, new FakeDatabaseDumper);
        $this->app->instance(SourceBackup::class, new class implements SourceBackup
        {
            public function run(?string $requestedBy): string
            {
                return 'fake-backup';
            }
        });
        // The databases of the fake cluster do not exist: "the branch" is read from the database of the tests.
        $this->app->scoped(BranchConnection::class, fn ($app) => new class($app['db'], $app['config']) extends BranchConnection
        {
            public function using(DatabaseBranch $branch, callable $callback): mixed
            {
                return $callback(DB::connection());
            }
        });

        config(['database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.username' => 'cluster_admin']);
    }

    public function test_the_scopes_of_the_cli_belong_to_personal_tokens_of_administrators_only(): void
    {
        // Never offered to an OAuth client, never to a user who is not an administrator.
        $this->assertSame([], array_intersect(AccessTokenScopes::CLI, AccessTokenScopes::ALL));
        $this->assertSame([], array_intersect(AccessTokenScopes::CLI, AccessTokenScopes::grantable(true)));
        $this->assertSame([], array_intersect(AccessTokenScopes::CLI, AccessTokenScopes::personal(false)));
        $this->assertSame(AccessTokenScopes::CLI, array_values(array_intersect(AccessTokenScopes::personal(true), AccessTokenScopes::CLI)));
        $this->assertSame([], array_diff(AccessTokenScopes::CLI, AccessTokenScopes::ADMIN_ONLY));
        $this->assertStringNotContainsString('schema:', (string) json_encode($this->app->make(OAuthMetadata::class)));

        $user = $this->makeUser('user');
        $device = $this->browserLogin($user);
        $body = ['name' => 'Command line', 'expires_at' => now()->addDays(7)->toIso8601String(), 'scopes' => ['schema:read', 'schema:write', 'branches']];
        $this->send($device, 'POST', '/api/access-tokens', $body)->assertStatus(422)->assertJsonValidationErrors(['scopes']);
        $this->send($device, 'POST', '/api/access-tokens', ['scopes' => ['rest:read']] + $body)->assertCreated();
        $this->send($device, 'GET', '/api/access-tokens/scopes')->assertOk()->assertJsonMissing(['schema:write'])->assertJsonMissing(['branches']);

        $device = $this->browserLogin($this->makeUser('admin'));
        $this->send($device, 'GET', '/api/access-tokens/scopes')->assertOk()->assertJsonFragment(['schema:read'])->assertJsonFragment(['schema:write'])->assertJsonFragment(['branches']);

        // The token an administrator creates in the Studio is the one the CLI uses.
        $plain = (string) $this->send($device, 'POST', '/api/access-tokens', $body)->assertCreated()->json('data.token');
        $cli = $this->tokenDevice($plain);
        $this->send($cli, 'GET', self::URL.'/whoami')->assertOk()->assertJsonPath('data.token.scopes', ['schema:read', 'schema:write', 'branches']);
        $this->send($cli, 'GET', self::URL.'/branches')->assertOk();

        // The same scopes on a token an OAuth client was issued open nothing here.
        AccessToken::query()->where('token_hash', AccessTokens::hash($plain))->toBase()->update(['kind' => 'oauth']);
        $this->send($cli, 'GET', self::URL.'/whoami')->assertStatus(403)->assertJsonPath('code', 'token_required');
        $this->send($cli, 'GET', self::URL.'/branches')->assertStatus(403)->assertJsonPath('code', 'token_required');
    }

    public function test_each_route_wants_a_token_its_scope_and_an_administrator(): void
    {
        $admin = $this->makeUser('admin');
        $files = ['files' => [['path' => 'notes.sql', 'sql' => 'create table public.decl_notes (id int);']]];
        $routes = [
            ['GET', '/schema/dump', 'schema:read'],
            ['GET', '/schema/types', 'schema:read'],
            // A diff runs the files in a disposable database: the scope that writes.
            ['POST', '/schema/diff', 'schema:write'],
            ['POST', '/schema/push', 'schema:write'],
            ['GET', '/branches', 'branches'],
            ['POST', '/branches', 'branches'],
            ['GET', '/branches/feature-a/diff', 'branches'],
            ['POST', '/branches/feature-a/merge', 'branches'],
            ['DELETE', '/branches/feature-a', 'branches'],
        ];

        // Every scope of the catalogue, studio:write included, opens none of them.
        $studio = $this->tokenDevice($this->token($admin, AccessTokenScopes::ALL));
        // The scopes, held by somebody who is not an administrator (or no longer).
        $demoted = $this->tokenDevice($this->token($this->makeUser('user'), AccessTokenScopes::CLI));
        // The session of an administrator: the Studio routes are the ones for it.
        $session = $this->browserLogin($admin);

        foreach ($routes as [$method, $path, $scope]) {
            $this->send($studio, $method, self::URL.$path, $files)->assertStatus(403)->assertJsonPath('error', 'insufficient_scope')->assertJsonPath('required_scope', $scope);
            $this->send($demoted, $method, self::URL.$path, $files)->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
            $this->send($session, $method, self::URL.$path, $files)->assertStatus(403)->assertJsonPath('code', 'token_required');
            $anonymous = [];
            $this->send($anonymous, $method, self::URL.$path, $files)->assertStatus(401);
        }

        // Reading never gives writing, and the other way round.
        $reader = $this->tokenDevice($this->token($admin, [AccessTokenScopes::SCHEMA_READ]));
        $this->send($reader, 'POST', self::URL.'/schema/push', $files)->assertStatus(403)->assertJsonPath('required_scope', 'schema:write');
        $this->send($reader, 'POST', self::URL.'/schema/diff', $files)->assertStatus(403)->assertJsonPath('required_scope', 'schema:write');
        $this->send($reader, 'GET', self::URL.'/branches')->assertStatus(403)->assertJsonPath('required_scope', 'branches');
        $writer = $this->tokenDevice($this->token($admin, [AccessTokenScopes::SCHEMA_WRITE]));
        $this->send($writer, 'GET', self::URL.'/schema/dump')->assertStatus(403)->assertJsonPath('required_scope', 'schema:read');

        // And the scopes of the CLI open nothing else: the Studio stays closed to them.
        $cli = $this->tokenDevice($this->token($admin, AccessTokenScopes::CLI));
        $this->send($cli, 'GET', '/api/studio/schema')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->send($cli, 'GET', '/api/studio/branches')->assertStatus(403);
        $this->send($cli, 'POST', '/api/studio/sql', ['query' => 'select 1'])->assertStatus(403);

        $this->assertSame(0, $this->cluster->created['database']);
        $this->assertSame(0, DatabaseBranch::query()->count());
    }

    public function test_whoami_answers_any_token_without_any_secret(): void
    {
        $user = $this->makeUser('user');
        $plain = $this->token($user, [AccessTokenScopes::REST_READ]);
        $device = $this->tokenDevice($plain);

        $response = $this->send($device, 'GET', self::URL.'/whoami')->assertOk()
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonPath('data.admin', false)
            ->assertJsonPath('data.token.scopes', ['rest:read'])
            ->assertJsonPath('data.project.mode', 'single');

        $this->assertStringNotContainsString($plain, (string) $response->getContent());
        $this->assertStringNotContainsString('password', (string) $response->getContent());

        $bad = $this->tokenDevice('sl_pat_'.str_repeat('a', 40));
        $this->send($bad, 'GET', self::URL.'/whoami')->assertStatus(401);
    }

    public function test_the_dump_is_deterministic_and_written_once(): void
    {
        DB::statement('create table public.decl_notes (id bigint generated by default as identity primary key, owner_id bigint, label text not null default \'new\')');
        DB::statement('create index decl_notes_label_idx on public.decl_notes (label)');
        DB::statement('alter table public.decl_notes enable row level security');
        DB::statement('create policy decl_notes_read on public.decl_notes for select to public using (owner_id = 1)');
        DB::statement('grant select on public.decl_notes to public');
        DB::statement('create table public."Decl Odd" (id int)');
        DB::statement('create function public.decl_one() returns int language sql as $$ select 1; $$');

        $schema = $this->app->make(DeclarativeSchema::class);
        $files = $schema->dump();

        $this->assertSame($files, $schema->dump());
        $this->assertSame(array_keys($files), array_unique(array_keys($files)));
        $table = $files['tables/decl_notes.sql'];
        $this->assertStringContainsString('create table public."decl_notes" ("id" bigint generated by default as identity not null', $table);
        $this->assertStringContainsString('add constraint "decl_notes_pkey" PRIMARY KEY (id);', $table);
        $this->assertStringContainsString('CREATE INDEX decl_notes_label_idx ON public.decl_notes USING btree (label);', $table);
        $this->assertStringContainsString('enable row level security;', $table);
        $this->assertStringContainsString('grant select on table public."decl_notes" to public;', $table);
        $this->assertStringNotContainsString('create policy', $table);
        $this->assertStringContainsString('create policy "decl_notes_read" on public."decl_notes"', $files['policies.sql']);
        $this->assertStringContainsString('FUNCTION public.decl_one()', $files['functions.sql']);
        $this->assertCount(1, preg_grep('#^tables/decl_odd-[0-9a-f]{8}\.sql$#', array_keys($files)));

        // What the guard lets through is what the dump writes.
        $guard = new StatementGuard;

        foreach ($files as $path => $sql) {
            $this->assertNotSame([], $guard->statements($sql, $path));
        }

        // The token sees the same files.
        $device = $this->tokenDevice($this->token($this->makeUser('admin'), [AccessTokenScopes::SCHEMA_READ]));
        $served = collect($this->send($device, 'GET', self::URL.'/schema/dump')->assertOk()->json('data.files'))->pluck('sql', 'path')->all();
        $this->assertSame($files, $served);
        $this->assertStringContainsString('export ', (string) $this->send($device, 'GET', self::URL.'/schema/types')->assertOk()->json('data.types'));

        $directory = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'declarative-'.bin2hex(random_bytes(6));

        try {
            $this->artisan('schema:dump', ['--path' => $directory])->assertExitCode(0);
            $first = $this->tree($directory);
            $this->assertSame(count($files), count($first));

            // A file for a table the database does not have is reported, and only removed when asked.
            File::put($directory.'/tables/decl_gone.sql', 'create table public.decl_gone (id int);');
            File::put($directory.'/notes.md', 'kept');
            $this->artisan('schema:dump', ['--path' => $directory])->expectsOutputToContain('tables/decl_gone.sql')->assertExitCode(0);
            $this->assertFileExists($directory.'/tables/decl_gone.sql');
            $this->artisan('schema:dump', ['--path' => $directory, '--clean' => true])->assertExitCode(0);

            $this->assertSame($first, $this->tree($directory));
            $this->assertFileExists($directory.'/notes.md');
            $this->assertSame($files, $schema->read($directory));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function injections(): array
    {
        return [
            'psql connect' => ["\\connect postgres\ncreate table public.t (id int);"],
            'copy program' => ["create table public.t (id int);\ncopy public.t from program 'id';"],
            'alter system' => ["alter system set log_statement = 'all';"],
            'create role' => ['create role intruder superuser login;'],
            'drop database' => ['drop database app_test;'],
            'psql include' => ['\\i /etc/passwd'],
            'select' => ['select pg_sleep(10);'],
            'hidden after a string' => ["comment on table public.t is 'x\\'; drop database app_test; --';"],
            'grant membership' => ['grant postgres to anon;'],
        ];
    }

    #[DataProvider('injections')]
    public function test_a_file_that_is_not_a_definition_is_refused_before_anything_runs(string $sql): void
    {
        config(['declarative.allow_push' => true]);
        $device = $this->tokenDevice($this->token($this->makeUser('admin'), AccessTokenScopes::CLI));
        $files = ['files' => [['path' => 'fine.sql', 'sql' => 'create table public.decl_fine (id int);'], ['path' => 'evil.sql', 'sql' => $sql]]];

        $this->send($device, 'POST', self::URL.'/schema/diff', $files)->assertStatus(422)->assertJsonPath('code', 'statement_refused');
        $this->send($device, 'POST', self::URL.'/schema/push', $files + ['confirm' => 'default', 'expected' => str_repeat('0', 64)])
            ->assertStatus(422);

        // Nothing was created in the cluster, nothing ran on the database of the tests.
        $this->assertSame(['role' => 0, 'database' => 0], $this->cluster->created);
        $this->assertSame([], $this->cluster->databases);
        $this->assertNull(DB::selectOne("select to_regclass('public.decl_fine') as t")->t);
    }

    public function test_file_names_and_sizes_are_checked_and_a_failed_cluster_leaves_nothing(): void
    {
        $device = $this->tokenDevice($this->token($this->makeUser('admin'), AccessTokenScopes::CLI));
        $sql = 'create table public.decl_fine (id int);';

        foreach (['../evil.sql', '/etc/passwd.sql', 'notes.txt', 'a\\b.sql', 'C:/x.sql', ''] as $path) {
            $this->send($device, 'POST', self::URL.'/schema/diff', ['files' => [['path' => $path, 'sql' => $sql]]])->assertStatus(422);
        }

        $this->send($device, 'POST', self::URL.'/schema/diff', ['files' => []])->assertStatus(422);
        $this->send($device, 'POST', self::URL.'/schema/diff', ['files' => 'create role x'])->assertStatus(422);

        config(['declarative.max_bytes' => 1024]);
        $this->send($device, 'POST', self::URL.'/schema/diff', ['files' => [['path' => 'big.sql', 'sql' => $sql.' -- '.str_repeat('x', 2000)]]])->assertStatus(413)->assertJsonPath('code', 'schema_files_too_large');
        $this->assertSame(0, $this->cluster->created['database']);

        // The cluster fails half way: the role that was created is dropped, the error says nothing of the password.
        config(['declarative.max_bytes' => 100000]);
        $this->cluster->failOn = 'secureDatabase';
        $this->cluster->failWith = 'connection refused';
        $response = $this->send($device, 'POST', self::URL.'/schema/diff', ['files' => [['path' => 'fine.sql', 'sql' => $sql]]])->assertStatus(409)->assertJsonPath('code', 'scratch_failed');
        $this->assertSame(1, $this->cluster->created['database']);
        $this->assertSame([], $this->cluster->databases);
        $this->assertSame([], $this->cluster->roles);
        $this->assertStringNotContainsString('password', (string) $response->getContent());
        $this->assertSame(0, DatabaseBranch::query()->count());

        // Without an administration role, nothing is even tried.
        config(['database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.username' => '']);
        $this->send($device, 'POST', self::URL.'/schema/diff', ['files' => [['path' => 'fine.sql', 'sql' => $sql]]])->assertStatus(409)->assertJsonPath('code', 'admin_role_missing');
    }

    public function test_branches_are_driven_by_a_token_that_holds_the_scope(): void
    {
        $admin = $this->makeUser('admin');
        $device = $this->tokenDevice($this->token($admin, [AccessTokenScopes::BRANCHES]));

        $this->send($device, 'GET', self::URL.'/branches')->assertOk()->assertJsonPath('data', []);
        $created = $this->send($device, 'POST', self::URL.'/branches', ['name' => 'feature-a'])->assertCreated()->assertJsonPath('data.name', 'feature-a');
        $this->assertArrayNotHasKey('db_password', $created->json('data'));
        $this->send($device, 'GET', self::URL.'/branches')->assertOk()->assertJsonPath('data.0.name', 'feature-a');
        $diff = $this->send($device, 'GET', self::URL.'/branches/feature-a/diff')->assertOk();
        $this->assertSame(hash('sha256', ''), $diff->json('data.fingerprint'));

        // Merging is off unless the installation says so; then it wants the name and the fingerprint.
        $merge = ['confirm' => 'feature-a', 'expected' => $diff->json('data.fingerprint')];
        $this->send($device, 'POST', self::URL.'/branches/feature-a/merge', $merge)->assertStatus(403)->assertJsonPath('code', 'merge_disabled');
        config(['branches.allow_merge' => true]);
        $this->send($device, 'POST', self::URL.'/branches/feature-a/merge', ['confirm' => 'other'] + $merge)->assertStatus(422)->assertJsonPath('code', 'confirmation_required');
        $this->send($device, 'POST', self::URL.'/branches/feature-a/merge', ['confirm' => 'feature-a'])->assertStatus(422);
        $this->send($device, 'POST', self::URL.'/branches/feature-a/merge', $merge)->assertStatus(409)->assertJsonPath('code', 'nothing_to_merge');

        // A deletion wants the name again, in the request.
        $this->send($device, 'DELETE', self::URL.'/branches/feature-a')->assertStatus(422)->assertJsonPath('code', 'confirmation_required');
        $this->send($device, 'DELETE', self::URL.'/branches/feature-a', ['confirm' => 'feature-b'])->assertStatus(422);
        $this->assertCount(1, $this->cluster->databases);
        $this->send($device, 'DELETE', self::URL.'/branches/feature-a', ['confirm' => 'feature-a'])->assertNoContent();
        $this->assertSame([], $this->cluster->databases);
        $this->send($device, 'DELETE', self::URL.'/branches/feature-a', ['confirm' => 'feature-a'])->assertStatus(404);
    }

    public function test_a_refused_diff_is_audited_and_a_file_name_cannot_end_with_a_new_line(): void
    {
        $device = $this->tokenDevice($this->token($this->makeUser('admin'), [AccessTokenScopes::SCHEMA_WRITE]));

        $this->send($device, 'POST', self::URL.'/schema/diff', ['files' => [['path' => 'evil.sql', 'sql' => 'select pg_sleep(10);']]])->assertStatus(422);

        $event = Activity::query()->where('event', 'schema.cli_diff')->sole();
        $this->assertSame('studio', $event->log_name);
        $this->assertSame('statement_refused', $event->properties['refused']);
        $this->assertSame('cli', $event->properties['via']);
        $this->assertStringNotContainsString('pg_sleep', (string) json_encode($event->properties));

        // `$` would let "x.sql\n" through; the trimming of a request never sees this call.
        foreach (["x.sql\n", "tables/x.sql\n", "x.sql\r\n"] as $path) {
            try {
                $this->app->make(DeclarativeSchema::class)->diff([$path => 'create table public.decl_fine (id int);']);
                $this->fail('Accepted.');
            } catch (BranchException $e) {
                $this->assertSame('statement_refused', $e->reason);
            }
        }

        // The number of statements is capped before anything is created.
        config(['declarative.max_statements' => 2]);
        $this->send($device, 'POST', self::URL.'/schema/diff', ['files' => [['path' => 'a.sql', 'sql' => 'create table public.a (id int); create table public.b (id int);'], ['path' => 'b.sql', 'sql' => 'create table public.c (id int);']]])
            ->assertStatus(413)->assertJsonPath('code', 'schema_files_too_large');

        $this->assertSame(['role' => 0, 'database' => 0], $this->cluster->created);
        $this->assertSame(0, DatabaseBranch::query()->count());
    }

    public function test_a_push_is_opened_by_its_own_switch_only(): void
    {
        // The switch of the schema designer of the Studio is another matter.
        config(['studio.schema.allow_writes' => true, 'declarative.allow_push' => false]);
        $device = $this->tokenDevice($this->token($this->makeUser('admin'), AccessTokenScopes::CLI));
        $body = ['files' => [['path' => 'fine.sql', 'sql' => 'create table public.decl_fine (id int);']], 'confirm' => 'default', 'expected' => str_repeat('0', 64)];

        $this->send($device, 'POST', self::URL.'/schema/push', $body)->assertStatus(403)->assertJsonPath('code', 'push_disabled');
        $this->assertSame(0, $this->cluster->created['database']);

        $this->assertFalse((bool) config('declarative.allow_code_push'));
        $this->assertFalse((bool) config('declarative.allow_security_push'));
    }

    public function test_the_disposable_database_is_in_the_registry_before_it_exists_and_is_closed(): void
    {
        $this->app->instance(BranchSchema::class, new class extends BranchSchema
        {
            public function extensions(Connection $connection): array
            {
                return ['dblink', 'file_fdw', 'http', 'pg_net', 'pgcrypto', 'postgres_fdw', 'vector'];
            }
        });
        $manager = $this->app->make(BranchManager::class);

        $seen = $manager->scratch(function () use ($manager): array {
            $row = DatabaseBranch::query()->sole();

            return [
                'row' => $row,
                'limit' => $this->cluster->limits[$row->db_username] ?? null,
                'extensions' => $this->cluster->extensions[$row->db_name] ?? null,
                'label' => $this->cluster->labels[$row->db_name] ?? null,
                'listed' => $manager->list()->count(),
                'found' => $manager->find($row->name),
            ];
        });

        $this->assertSame(DatabaseBranch::STATUS_SCRATCH, $seen['row']->status);
        $this->assertTrue($seen['row']->expires_at->between(now()->addMinutes(5), now()->addMinutes(15)->addSecond()));
        // One session at a time, and nothing that reaches the network or the files of the server.
        $this->assertSame(1, $seen['limit']);
        $this->assertSame(['pgcrypto', 'vector'], $seen['extensions']);
        $this->assertStringStartsWith('supabase-laravel scratch ', (string) $seen['label']);
        // Never a branch anybody sees.
        $this->assertSame(0, $seen['listed']);
        $this->assertNull($seen['found']);
        // Dropped: its row goes with it.
        $this->assertSame(0, DatabaseBranch::query()->count());
        $this->assertSame([], $this->cluster->databases);

        // The list of what is refused belongs to the installation.
        config(['declarative.refused_extensions' => ['vector']]);
        $extensions = $manager->scratch(fn (): array => $this->cluster->extensions[DatabaseBranch::query()->sole()->db_name]);
        $this->assertSame(['dblink', 'file_fdw', 'http', 'pg_net', 'pgcrypto', 'postgres_fdw'], $extensions);

        // The drop fails (or the process died): the row stays, and `branches:prune` finishes the work once it expired.
        $this->cluster->failOn = 'dropDatabase';
        $manager->scratch(fn (): bool => true);
        $left = DatabaseBranch::query()->sole();
        $this->assertSame(DatabaseBranch::STATUS_SCRATCH, $left->status);
        $this->assertArrayHasKey($left->db_name, $this->cluster->databases);
        $this->assertSame(0, $manager->prune());

        $this->travel(16)->minutes();
        $this->assertSame(1, $manager->prune());
        $this->assertSame([], $this->cluster->databases);
        $this->assertSame([], $this->cluster->roles);
        $this->assertSame(DatabaseBranch::STATUS_DELETED, $left->refresh()->status);
    }

    public function test_prune_collects_the_disposable_databases_no_row_names(): void
    {
        $manager = $this->app->make(BranchManager::class);
        $label = (string) $manager->scratch(fn (): string => $this->cluster->labels[DatabaseBranch::query()->sole()->db_name]);
        $add = function (string $name, ?string $marked) {
            $this->cluster->roles[$name] = 'secret';
            $this->cluster->databases[$name] = $name;

            if ($marked !== null) {
                $this->cluster->labels[$name] = $marked;
            }

            return $name;
        };

        // Of another installation of the same cluster, or of nobody: never touched, however old.
        $foreign = $add('br_aaaaaaaaaaaaaaaa', 'supabase-laravel scratch someoneelse');
        $unlabelled = $add('br_bbbbbbbbbbbbbbbb', null);
        // Ours, but named by a row (a branch), or not named like a disposable database, or owned by another role.
        $known = $add('br_cccccccccccccccc', $label);
        DatabaseBranch::query()->create(['project_ref' => $manager->projectRef(), 'name' => 'feature-a', 'source_database' => 'x', 'db_name' => $known, 'db_username' => $known, 'db_password' => 'x', 'status' => DatabaseBranch::STATUS_READY]);
        $short = $add('br_short', $label);
        $owned = $add('br_dddddddddddddddd', $label);
        $this->cluster->databases[$owned] = 'somebody';
        // Ours, without a row, with an age.
        $young = $add('br_eeeeeeeeeeeeeeee', $label);
        $old = $add('br_ffffffffffffffff', $label);
        $this->cluster->ages = [$foreign => 9999, $unlabelled => 9999, $known => 9999, $short => 9999, $owned => 9999, $young => 29, $old => 30];

        $this->assertSame(1, $manager->prune());
        $this->assertSame([$foreign, $unlabelled, $known, $short, $owned, $young], array_keys($this->cluster->databases));
        $this->assertArrayNotHasKey($old, $this->cluster->roles);

        // The cluster does not tell the age: written down on a first pass, when nobody is connected...
        $blind = $add('br_gggggggggggggggg', $label);
        $busy = $add('br_hhhhhhhhhhhhhhhh', $label);
        $this->cluster->sessions[$busy] = 1;
        $this->assertSame(0, $manager->prune());
        $this->assertSame(DatabaseBranch::STATUS_STRAY, DatabaseBranch::query()->where('db_name', $blind)->sole()->status);
        $this->assertFalse(DatabaseBranch::query()->where('db_name', $busy)->exists());
        $this->assertSame(1, $manager->list()->count());

        // ... and dropped by a later one, not the next minute, and not while somebody is connected.
        $this->assertSame(0, $manager->prune());
        $this->travel(31)->minutes();
        $this->cluster->sessions[$blind] = 1;
        $this->assertSame(0, $manager->prune());
        $this->cluster->sessions[$blind] = 0;
        $this->assertSame(1, $manager->prune());

        $this->assertArrayNotHasKey($blind, $this->cluster->databases);
        $this->assertFalse(DatabaseBranch::query()->where('db_name', $blind)->exists());
        $this->assertSame([$foreign, $unlabelled, $known, $short, $owned, $young, $busy], array_keys($this->cluster->databases));
    }

    public function test_the_diff_printed_in_a_terminal_shows_control_characters_instead_of_sending_them(): void
    {
        $this->assertSame('a\x1b[2Jb\x07\x9b31m\x7f', SchemaDiff::visible("a\e[2Jb\x07\u{9b}31m\x7f"));
        $this->assertSame("été\tcafé\nligne", SchemaDiff::visible("été\tcafé\nligne"));
        $this->assertSame('a\x0db', SchemaDiff::visible("a\rb"));
        // Not UTF-8: nothing but printable ASCII goes out.
        $this->assertSame('a\xff\x1b[0m', SchemaDiff::visible("a\xff\e[0m"));

        $command = new class extends Command
        {
            /** @var list<string> */
            public array $lines = [];

            public function line($string, $style = null, $verbosity = null): void
            {
                $this->lines[] = (string) $string;
            }

            public function newLine($count = 1): static
            {
                return $this;
            }
        };

        SchemaDiff::describe($command, [
            'changes' => [['kind' => 'table', 'action' => 'add', 'table' => "t\e]0;owned\x07", 'name' => "n\e[2J", 'destructive' => false, 'code' => false, 'security' => false, 'statements' => [], 'phase' => 0]],
            'statements' => ["create table public.\"n\e[2J\" (\n  id int\n)"],
            'fingerprint' => str_repeat('f', 64),
            'destructive' => 0,
            'code' => 0,
            'security' => 0,
        ]);

        $printed = implode("\n", $command->lines);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0b-\x1f\x7f]/', $printed);
        $this->assertStringContainsString('t\x1b]0;owned\x07.n\x1b[2J', $printed);
        $this->assertStringContainsString("create table public.\"n\\x1b[2J\" (\n  id int\n);", $printed);
    }

    /**
     * @param  list<string>  $scopes
     */
    private function token(User $owner, array $scopes): string
    {
        return $this->app->make(AccessTokens::class)->create($owner, 'cli', $scopes, now()->addDay(), null, null, null)['plain'];
    }

    /**
     * @return array<string, string> relative path => sha1
     */
    private function tree(string $directory): array
    {
        $tree = [];

        foreach (File::allFiles($directory) as $file) {
            if ($file->getExtension() === 'sql') {
                $tree[str_replace('\\', '/', $file->getRelativePathname())] = sha1($file->getContents());
            }
        }

        ksort($tree);

        return $tree;
    }
}
