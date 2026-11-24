<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Branches\BranchConnection;
use App\Branches\BranchDiff;
use App\Branches\BranchException;
use App\Branches\BranchManager;
use App\Branches\SourceBackup;
use App\Models\DatabaseBranch;
use App\Models\DatabaseBranchOperation;
use App\Models\User;
use App\Platform\Backup\DatabaseDumper;
use App\Platform\Provisioning\DatabaseProvisioner;
use App\Platform\Provisioning\PostgresDatabaseProvisioner;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Feature\Platform\Support\FakeDatabaseDumper;
use Tests\Feature\Platform\Support\FakeDatabaseProvisioner;

/**
 * Studio > Branches with a cluster in memory (no database is created): who
 * may do what, what is asked of the cluster and with which names, and the
 * life of a branch in the registry. DatabaseBranchesRealTest runs the same
 * on real databases.
 */
class DatabaseBranchesTest extends AuthTestCase
{
    private const URL = '/api/studio/branches';

    /** @var array<string, mixed> */
    private array $device = [];

    private FakeDatabaseProvisioner $cluster;

    private FakeDatabaseDumper $dumper;

    /** Runs in the middle of a merge: after the first check, before the lock. */
    public ?Closure $duringBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->cluster = new FakeDatabaseProvisioner;
        $this->dumper = new FakeDatabaseDumper;
        $this->app->instance(DatabaseProvisioner::class, $this->cluster);
        $this->app->instance(DatabaseDumper::class, $this->dumper);
        $this->app->instance(SourceBackup::class, new class($this) implements SourceBackup
        {
            public function __construct(private readonly DatabaseBranchesTest $test) {}

            public function run(?string $requestedBy): string
            {
                if ($this->test->duringBackup !== null) {
                    ($this->test->duringBackup)();
                }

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

    public function test_an_administrator_creates_a_schema_only_branch_with_derived_names(): void
    {
        $admin = $this->signIn();

        $this->branches('GET')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.missing', []);

        $response = $this->branches('POST', '', ['name' => 'feature-a'])->assertCreated()
            ->assertJsonPath('data.name', 'feature-a')
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.with_data', false)
            ->assertJsonPath('data.strategy', 'dump');

        // Neither the database, the role nor the password ever leave the API.
        $this->assertSame(['name', 'status', 'with_data', 'strategy', 'created_by', 'error', 'expired', 'expires_at', 'merged_at', 'created_at'], array_keys($response->json('data')));

        $branch = DatabaseBranch::query()->where('name', 'feature-a')->firstOrFail();
        $this->assertMatchesRegularExpression('/^br_[a-z0-9]{16}$/', $branch->db_name);
        $this->assertSame($branch->db_name, $branch->db_username);
        $this->assertSame($admin->email, $branch->created_by);
        $this->assertNotNull($branch->source_fingerprint);
        $this->assertTrue($branch->expires_at->isFuture());
        // Encrypted at rest.
        $this->assertNotSame($branch->db_password, $branch->getRawOriginal('db_password'));

        // Its own role, its own database, closed to the others; the copy is schema only.
        $this->assertSame([$branch->db_name => $branch->db_name], $this->cluster->databases);
        $this->assertArrayHasKey($branch->db_name, $this->cluster->roles);
        $this->assertSame([$branch->db_name], $this->cluster->secured);
        $source = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertSame(['dump', $source, config('database.connections.'.config('database.default').'.username'), true], $this->dumper->calls[0]);
        $this->assertSame(['restore', $branch->db_name, $branch->db_name, false], $this->dumper->calls[1]);

        $this->assertSame('done', DatabaseBranchOperation::query()->where('branch_id', $branch->id)->where('type', 'create')->value('status'));
        $this->assertSame(1, Activity::query()->where('event', 'branch.created')->count());

        $this->branches('POST', '', ['name' => 'feature-a'])->assertStatus(409)->assertJsonPath('code', 'name_taken');
    }

    public function test_a_branch_with_data_is_copied_as_a_template_when_the_source_is_free(): void
    {
        $this->signIn();
        $this->cluster->copyable = true;

        $this->branches('POST', '', ['name' => 'with-rows', 'with_data' => true])->assertCreated()->assertJsonPath('data.strategy', 'template')->assertJsonPath('data.with_data', true);
        $this->assertSame([], $this->dumper->calls);
        $this->assertCount(1, $this->cluster->copied);

        // Somebody is connected to the source: dumped, rows included.
        $this->cluster->copyable = false;
        $this->branches('POST', '', ['name' => 'with-rows-2', 'with_data' => true])->assertCreated()->assertJsonPath('data.strategy', 'dump');
        $this->assertFalse($this->dumper->calls[0][3]);
    }

    public function test_creation_is_refused_without_the_prerequisites_and_leaves_nothing_behind(): void
    {
        $this->signIn();

        foreach (['Feature', 'a', 'a b', 'drop;table', '../x', str_repeat('a', 41)] as $name) {
            $this->branches('POST', '', ['name' => $name])->assertStatus(422);
        }

        // The source lets every role connect: the role of a branch could reach it.
        $this->cluster->open = [(string) config('database.connections.'.config('database.default').'.database')];
        $this->branches('POST', '', ['name' => 'feature-a'])->assertStatus(409)->assertJsonPath('code', 'source_open');
        $this->cluster->open = [];

        $this->cluster->capable = false;
        $this->branches('POST', '', ['name' => 'feature-a'])->assertStatus(409)->assertJsonPath('code', 'admin_role_missing');
        $this->branches('GET')->assertJsonPath('meta.missing', ['admin_role']);
        $this->cluster->capable = true;

        $this->assertSame(0, DatabaseBranch::query()->count());
        $this->assertSame([], $this->cluster->databases);

        // A copy that fails: the database and the role are dropped, the error holds no password.
        $this->dumper->failRestore = true;
        $response = $this->branches('POST', '', ['name' => 'feature-a'])->assertStatus(422)->assertJsonPath('code', 'create_failed');
        $branch = DatabaseBranch::query()->firstOrFail();
        $this->assertSame('failed', $branch->status);
        $this->assertStringNotContainsString($branch->db_password, (string) $response->json('message'));
        $this->assertStringNotContainsString($branch->db_password, (string) $branch->error);
        $this->assertSame([], $this->cluster->databases);
        $this->assertSame([], $this->cluster->roles);
        $this->dumper->failRestore = false;

        config(['branches.max' => 1]);
        $this->branches('POST', '', ['name' => 'feature-b'])->assertStatus(409)->assertJsonPath('code', 'too_many_branches');
    }

    public function test_only_an_administrator_session_reaches_the_branches(): void
    {
        $this->device = $this->browserLogin($this->makeUser('user'));
        $this->branches('GET')->assertStatus(403);
        $this->branches('POST', '', ['name' => 'feature-a'])->assertStatus(403);

        // A token of an administrator, with every scope: never.
        $token = $this->app->make(AccessTokens::class)->create($this->makeUser('admin'), 'script', AccessTokenScopes::ALL, now()->addDay(), null, null, null)['plain'];
        $device = $this->tokenDevice($token);

        foreach ([['GET', ''], ['POST', ''], ['GET', '/feature-a/diff'], ['POST', '/feature-a/merge'], ['DELETE', '/feature-a']] as [$method, $path]) {
            $this->send($device, $method, self::URL.$path, ['name' => 'feature-a'])->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        }

        $this->assertSame(0, DatabaseBranch::query()->count());
    }

    public function test_the_branch_header_is_refused_to_tokens_and_to_unknown_branches(): void
    {
        $this->signIn();
        $this->branches('POST', '', ['name' => 'feature-a'])->assertCreated();

        // A token that may read the schema of the main database never reads a branch.
        $token = $this->app->make(AccessTokens::class)->create($this->makeUser('admin'), 'script', AccessTokenScopes::ALL, now()->addDay(), null, null, null)['plain'];
        $device = $this->tokenDevice($token);
        $this->send($device, 'GET', '/api/studio/schema')->assertOk();
        $this->send($device, 'GET', '/api/studio/schema', [], ['X-Branch' => 'feature-a'])->assertStatus(403)->assertJsonPath('code', 'branch_forbidden');
        $this->send($device, 'GET', '/api/studio/policies', [], ['X-Branch' => 'feature-a'])->assertStatus(403)->assertJsonPath('code', 'branch_forbidden');

        // Unknown, of another project, not ready or expired: there is no such branch.
        $this->send($this->device, 'GET', '/api/studio/schema', [], ['X-Branch' => 'nope'])->assertStatus(404)->assertJsonPath('code', 'branch_not_found');
        $this->send($this->device, 'GET', '/api/studio/schema', [], ['X-Branch' => 'Robert"; drop'])->assertStatus(404);

        $branch = DatabaseBranch::query()->firstOrFail();
        $branch->forceFill(['project_ref' => 'someoneelse'])->save();
        $this->send($this->device, 'GET', '/api/studio/schema', [], ['X-Branch' => 'feature-a'])->assertStatus(404);
        $this->branches('GET')->assertJsonPath('data', []);
        $this->branches('GET', '/feature-a/diff')->assertStatus(404);
        $this->branches('DELETE', '/feature-a')->assertStatus(404);
        $this->assertArrayHasKey($branch->db_name, $this->cluster->databases);

        $branch->forceFill(['project_ref' => $this->app->make(BranchManager::class)->projectRef(), 'expires_at' => now()->subMinute()])->save();
        $this->send($this->device, 'POST', '/api/studio/sql', ['query' => 'select 1'], ['X-Branch' => 'feature-a'])->assertStatus(404);

        $branch->forceFill(['expires_at' => null, 'status' => 'failed'])->save();
        $this->send($this->device, 'POST', '/api/studio/sql', ['query' => 'select 1'], ['X-Branch' => 'feature-a'])->assertStatus(404);
    }

    public function test_deleting_drops_only_what_the_branch_owns(): void
    {
        $this->signIn();
        $this->branches('POST', '', ['name' => 'feature-a'])->assertCreated();
        $branch = DatabaseBranch::query()->firstOrFail();
        $name = $branch->db_name;

        // A row that names the source, or a database this feature did not name: untouched.
        $source = (string) config('database.connections.'.config('database.default').'.database');
        $this->cluster->databases[$source] = $source;

        foreach ([$source, 'postgres', 'br_short', 'other_'.substr($name, 3)] as $foreign) {
            $branch->forceFill(['db_name' => $foreign, 'db_username' => $foreign])->save();
            $this->branches('DELETE', '/feature-a')->assertStatus(409)->assertJsonPath('code', 'branch_protected');
        }

        // The database is owned by another role: the cluster refuses.
        $branch->forceFill(['db_name' => $name, 'db_username' => $name])->save();
        $this->cluster->databases[$name] = 'somebody';
        $this->branches('DELETE', '/feature-a')->assertStatus(409)->assertJsonPath('code', 'delete_failed');
        $this->assertSame('ready', $branch->refresh()->status);

        $this->cluster->databases[$name] = $name;
        $this->branches('DELETE', '/feature-a')->assertNoContent();

        $this->assertSame([$source => $source], $this->cluster->databases);
        $this->assertSame([], $this->cluster->roles);
        $this->assertSame('deleted', $branch->refresh()->status);
        $this->branches('GET')->assertJsonPath('data', []);
        $this->assertSame(1, Activity::query()->where('event', 'branch.deleted')->count());

        // The name is free again.
        $this->branches('POST', '', ['name' => 'feature-a'])->assertCreated();
    }

    public function test_expired_branches_are_pruned(): void
    {
        $this->signIn();
        $this->branches('POST', '', ['name' => 'old-one'])->assertCreated();
        $this->branches('POST', '', ['name' => 'fresh-one'])->assertCreated();
        DatabaseBranch::query()->where('name', 'old-one')->update(['expires_at' => now()->subHour()]);

        $this->branches('GET')->assertJsonPath('data.1.name', 'old-one')->assertJsonPath('data.1.expired', true);

        $this->assertSame(0, Artisan::call('branches:prune'));
        $this->assertStringContainsString('1 expired', Artisan::output());

        $this->assertSame('deleted', DatabaseBranch::query()->where('name', 'old-one')->value('status'));
        $this->assertSame('ready', DatabaseBranch::query()->where('name', 'fresh-one')->value('status'));
        $this->assertCount(1, $this->cluster->databases);
        $this->assertSame('prune', DatabaseBranchOperation::query()->orderByDesc('id')->value('type'));

        config(['branches.ttl_hours' => 0]);
        $this->branches('POST', '', ['name' => 'forever'])->assertCreated()->assertJsonPath('data.expires_at', null);
    }

    public function test_the_commands_list_create_and_delete(): void
    {
        $this->assertSame(0, Artisan::call('branches:create', ['name' => 'from-cli', '--from' => 'main']));
        $this->assertSame('cli', DatabaseBranch::query()->where('name', 'from-cli')->value('created_by'));

        $this->assertSame(1, Artisan::call('branches:create', ['name' => 'other', '--from' => 'feature-x']));
        $this->assertSame(1, Artisan::call('branches:create', ['name' => 'Bad Name']));

        $this->assertSame(0, Artisan::call('branches:list'));
        $this->assertStringContainsString('from-cli', Artisan::output());

        $this->assertSame(1, Artisan::call('branches:delete', ['name' => 'nope', '--force' => true]));
        $this->assertSame(0, Artisan::call('branches:delete', ['name' => 'from-cli', '--force' => true]));
        $this->assertSame([], $this->cluster->databases);
    }

    public function test_merging_is_switched_off_by_default_and_asks_for_the_name(): void
    {
        $this->signIn();
        $this->branches('POST', '', ['name' => 'feature-a'])->assertCreated();

        $this->branches('GET')->assertJsonPath('meta.mergeable', false);
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a'])->assertStatus(403)->assertJsonPath('code', 'merge_disabled');

        config(['branches.allow_merge' => true]);
        $read = str_repeat('0', 64);
        $this->branches('POST', '/feature-a/merge', [])->assertStatus(422);
        // The fingerprint of the diff that was read is part of the request.
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a'])->assertStatus(422);
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => 'not-a-fingerprint'])->assertStatus(422);
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'other', 'expected' => $read])->assertStatus(422)->assertJsonPath('code', 'confirmation_required');
        $this->branches('POST', '/nope/merge', ['confirm' => 'nope', 'expected' => $read])->assertStatus(404);
    }

    public function test_a_merge_applies_the_diff_that_was_read_and_asks_before_running_code_or_opening_access(): void
    {
        $this->signIn();
        config(['branches.allow_merge' => true]);
        DB::statement('create table merge_probe (id int, label text)');
        $this->branches('POST', '', ['name' => 'feature-a'])->assertCreated();
        $branch = DatabaseBranch::query()->firstOrFail();

        // "The branch" switched row level security off on a table that had it.
        $base = json_decode((string) $branch->source_schema, true);
        $base['tables']['merge_probe']['rls'] = true;
        $branch->forceFill(['source_schema' => json_encode($base)])->save();

        $diff = $this->branches('GET', '/feature-a/diff')->assertOk()
            ->assertJsonPath('data.code', 0)
            ->assertJsonPath('data.security', 1)
            ->assertJsonPath('data.changes.0.security', true)
            ->assertJsonPath('data.changes.0.code', false);
        $read = (string) $diff->json('data.fingerprint');
        $this->assertSame(hash('sha256', (string) $diff->json('data.migration')), $read);

        // Another diff than the one that was read is never merged.
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => str_repeat('0', 64), 'allow_security_changes' => true])
            ->assertStatus(409)->assertJsonPath('code', 'diff_changed');

        // Weakening an access rule needs an agreement of its own, whatever else was agreed to.
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'allow_destructive' => true, 'allow_code' => true, 'accept_source_changes' => true])
            ->assertStatus(409)->assertJsonPath('code', 'security_changes');
        $this->assertSame(0, Activity::query()->where('event', 'branch.merge_security_changes')->count());
        $this->assertNull($branch->refresh()->merged_at);

        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'allow_security_changes' => true])->assertOk();
        $this->assertSame(1, Activity::query()->where('event', 'branch.merged')->count());
        $event = Activity::query()->where('event', 'branch.merge_security_changes')->sole();
        $this->assertSame(['drop rls merge_probe'], $event->properties['changes']);
        $this->assertSame('feature-a', $event->properties['branch']);

        // "The branch" now has a CHECK: the main database would evaluate its expression.
        DB::statement('alter table merge_probe add constraint merge_probe_positive check (id > 0)');
        $diff = $this->branches('GET', '/feature-a/diff')->assertOk()->assertJsonPath('data.code', 1)->assertJsonPath('data.security', 0);
        $read = (string) $diff->json('data.fingerprint');

        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'accept_source_changes' => true, 'allow_destructive' => true, 'allow_security_changes' => true])
            ->assertStatus(409)->assertJsonPath('code', 'code_changes');

        // The command line asks for the same agreement.
        $this->assertSame(1, Artisan::call('branches:merge', ['name' => 'feature-a', '--force' => true, '--accept-source-changes' => true]));
        $this->assertStringContainsString('--allow-code', Artisan::output());
        $this->assertSame(1, Activity::query()->where('event', 'branch.merged')->count());

        // The branch changes between the reading and the merge (here: during the backup, before the lock).
        $this->duringBackup = function (): void {
            DB::statement('alter table merge_probe add constraint merge_probe_small check (id < 1000)');
            $this->duringBackup = null;
        };
        $this->branches('POST', '/feature-a/merge', ['confirm' => 'feature-a', 'expected' => $read, 'accept_source_changes' => true, 'allow_code' => true])
            ->assertStatus(409)->assertJsonPath('code', 'diff_changed');
        $this->assertSame(1, Activity::query()->where('event', 'branch.merged')->count());

        // The same from the command line: what was printed is not what would be applied.
        $this->duringBackup = function (): void {
            DB::statement('alter table merge_probe add constraint merge_probe_other check (id <> 7)');
            $this->duringBackup = null;
        };
        $this->assertSame(1, Artisan::call('branches:merge', ['name' => 'feature-a', '--force' => true, '--accept-source-changes' => true, '--allow-code' => true]));
        $this->assertStringContainsString('changed since its differences were read', Artisan::output());
        $this->assertSame('ready', $branch->refresh()->status);
    }

    public function test_a_session_of_another_role_on_the_new_database_fails_the_creation(): void
    {
        $this->signIn();
        $this->cluster->intruders = 1;

        $response = $this->branches('POST', '', ['name' => 'feature-a'])->assertStatus(422)->assertJsonPath('code', 'create_failed');
        $this->assertStringContainsString('session of another role', (string) $response->json('message'));
        $this->assertSame('failed', DatabaseBranch::query()->where('name', 'feature-a')->value('status'));
        // Nothing was restored into it, and nothing is left of it.
        $this->assertNotContains('restore', array_column($this->dumper->calls, 0));
        $this->assertSame([], $this->cluster->databases);
        $this->assertSame([], $this->cluster->roles);

        // A copy as a template is checked the same way, and does not fall back to a dump.
        $this->cluster->copyable = true;
        $this->branches('POST', '', ['name' => 'feature-b', 'with_data' => true])->assertStatus(422)->assertJsonPath('code', 'create_failed');
        $this->assertSame([], $this->dumper->calls);
        $this->assertSame([], $this->cluster->databases);

        $this->cluster->intruders = 0;
        $this->branches('POST', '', ['name' => 'feature-c', 'with_data' => true])->assertCreated()->assertJsonPath('data.strategy', 'template');
    }

    public function test_changes_that_run_code_or_open_access_are_flagged(): void
    {
        $column = static fn (?string $default = null, string $generated = '', string $type = 'text'): array => ['type' => $type, 'not_null' => false, 'default' => $default, 'identity' => '', 'generated' => $generated];
        $policy = static fn (string $using): array => ['permissive' => 'PERMISSIVE', 'command' => 'SELECT', 'roles' => ['public'], 'using' => $using, 'check' => null];
        $table = static fn (array $parts = []): array => $parts + ['rls' => true, 'force_rls' => true, 'columns' => ['id' => $column(null, '', 'integer')], 'constraints' => [], 'indexes' => [], 'expression_indexes' => [], 'policies' => [], 'grants' => []];

        $base = [
            'tables' => [
                'notes' => $table(['policies' => ['notes_read' => $policy('(owner_id = 1)'), 'notes_old' => $policy('true'), 'notes_guard' => $policy('is_member(id)')]]),
            ],
            'functions' => [],
            'routines' => [],
        ];

        $branch = [
            'tables' => [
                'notes' => $table([
                    'rls' => false,
                    'force_rls' => false,
                    'columns' => [
                        'id' => $column(null, '', 'bigint'),
                        'label' => $column("'draft'::text"),
                        'amount' => $column("'-1.50'::numeric(10,2)"),
                        'created' => $column('now()'),
                        'position' => $column("nextval('notes_position_seq'::regclass)", '', 'integer'),
                        'slug' => $column('lower(label)', 's'),
                        'token' => $column('make_token()'),
                    ],
                    'constraints' => [
                        'notes_pkey' => ['type' => 'p', 'definition' => 'PRIMARY KEY (id)'],
                        'notes_owner_fk' => ['type' => 'f', 'definition' => 'FOREIGN KEY (id) REFERENCES users(id)'],
                        'notes_valid' => ['type' => 'c', 'definition' => 'CHECK (is_valid(id))'],
                        'notes_no_overlap' => ['type' => 'x', 'definition' => 'EXCLUDE USING gist (id WITH =)'],
                    ],
                    'indexes' => [
                        'notes_label_idx' => 'CREATE INDEX notes_label_idx ON public.notes USING btree (label)',
                        'notes_lower_idx' => 'CREATE INDEX notes_lower_idx ON public.notes USING btree (lower(label))',
                        'notes_some_idx' => 'CREATE INDEX notes_some_idx ON public.notes USING btree (label) WHERE (id > 0)',
                    ],
                    'expression_indexes' => ['notes_lower_idx', 'notes_some_idx'],
                    'policies' => ['notes_read' => $policy('true'), 'notes_new' => $policy('(id > 0)'), 'notes_guard' => $policy('is_member(id)')],
                    'grants' => ['anon:SELECT', 'app_reader:SELECT', 'public:INSERT'],
                ]),
                'fresh' => $table(['columns' => ['id' => $column(null, '', 'integer'), 'code' => $column('make_token()')]]),
                'plain' => $table(['columns' => ['id' => $column('0', '', 'integer')]]),
            ],
            'functions' => [],
            'routines' => [],
        ];

        $flags = [];

        foreach ((new BranchDiff)->compare($base, $branch) as $change) {
            $flags[$change['action'].' '.$change['kind'].' '.$change['table'].'.'.$change['name']] = ($change['code'] ? 'code' : '').($change['security'] ? 'security' : '');
        }

        $expected = [
            // Evaluated on the main database: its own agreement.
            'alter column notes.id' => 'code',
            'add column notes.slug' => 'code',
            'add column notes.token' => 'code',
            'add constraint notes.notes_valid' => 'code',
            'add constraint notes.notes_no_overlap' => 'code',
            'add index notes.notes_lower_idx' => 'code',
            'add index notes.notes_some_idx' => 'code',
            // A new PERMISSIVE policy lets more rows through: both agreements.
            'add policy notes.notes_new' => 'codesecurity',
            'add table fresh.fresh' => 'code',
            // Opens something: its own agreement.
            'drop rls notes.notes' => 'security',
            'alter rls notes.notes' => 'security',
            'drop policy notes.notes_old' => 'security',
            'drop policy notes.notes_read' => 'security',
            'add policy notes.notes_read' => 'codesecurity',
            'add grant notes.anon:SELECT' => 'security',
            'add grant notes.public:INSERT' => 'security',
            // A grant to any role but the owner, not only to `public` and `anon`.
            'add grant notes.app_reader:SELECT' => 'security',
            // Neither.
            'add column notes.label' => '',
            'add column notes.amount' => '',
            'add column notes.created' => '',
            'add column notes.position' => '',
            'add constraint notes.notes_pkey' => '',
            'add constraint notes.notes_owner_fk' => '',
            'add index notes.notes_label_idx' => '',
            'add table plain.plain' => '',
        ];

        foreach ($expected as $change => $flag) {
            $this->assertSame($flag, $flags[$change] ?? 'missing', $change);
        }
    }

    public function test_a_function_is_merged_with_its_rights_and_never_public_when_it_is_security_definer(): void
    {
        $policy = ['permissive' => 'PERMISSIVE', 'command' => 'SELECT', 'roles' => ['public'], 'using' => 'is_member(id)', 'check' => null];
        $tables = ['notes' => ['rls' => true, 'force_rls' => false, 'columns' => [], 'constraints' => [], 'indexes' => [], 'expression_indexes' => [], 'policies' => ['notes_guard' => $policy], 'grants' => []]];

        $base = [
            'tables' => $tables,
            'functions' => [
                'public.changed()' => 'CREATE OR REPLACE FUNCTION public.changed() v1',
                'public.is_member(integer)' => 'CREATE OR REPLACE FUNCTION public.is_member(integer) v1',
                'public.same()' => 'CREATE OR REPLACE FUNCTION public.same() v1',
                'public.closed()' => 'CREATE OR REPLACE PROCEDURE public.closed() v1',
            ],
            'routines' => [
                'public.changed()' => ['definer' => false, 'grants' => ['old_role:EXECUTE', 'public:EXECUTE']],
                'public.is_member(integer)' => ['definer' => false, 'grants' => ['public:EXECUTE']],
                'public.same()' => ['definer' => false, 'grants' => ['old_role:EXECUTE']],
                'public.closed()' => ['definer' => false, 'grants' => []],
            ],
        ];

        $branch = [
            'tables' => $tables,
            'functions' => [
                'public.changed()' => 'CREATE OR REPLACE FUNCTION public.changed() v2',
                'public.is_member(integer)' => 'CREATE OR REPLACE FUNCTION public.is_member(integer) v2',
                'public.same()' => 'CREATE OR REPLACE FUNCTION public.same() v1',
                'public.closed()' => 'CREATE OR REPLACE PROCEDURE public.closed() v1',
                'public.sudo()' => 'CREATE OR REPLACE FUNCTION public.sudo() SECURITY DEFINER',
                'public.fresh()' => 'CREATE OR REPLACE FUNCTION public.fresh()',
            ],
            'routines' => [
                'public.changed()' => ['definer' => false, 'grants' => ['app_role:EXECUTE']],
                'public.is_member(integer)' => ['definer' => false, 'grants' => ['public:EXECUTE']],
                'public.same()' => ['definer' => false, 'grants' => ['anon:EXECUTE']],
                'public.closed()' => ['definer' => false, 'grants' => ['app_role:EXECUTE']],
                'public.sudo()' => ['definer' => true, 'grants' => ['app_role:EXECUTE', 'public:EXECUTE']],
                'public.fresh()' => ['definer' => false, 'grants' => ['public:EXECUTE']],
            ],
        ];

        $changes = [];

        foreach ((new BranchDiff)->compare($base, $branch) as $change) {
            $changes[$change['action'].' '.$change['kind'].' '.$change['name']] = $change;
        }

        // The rights of the branch replace those the function had: `create or replace` alone would keep them.
        $this->assertSame([
            'CREATE OR REPLACE FUNCTION public.changed() v2',
            'revoke all on function public.changed() from public',
            'revoke execute on function public.changed() from "old_role"',
            'grant execute on function public.changed() to "app_role"',
        ], $changes['alter function public.changed()']['statements']);
        $this->assertTrue($changes['alter function public.changed()']['code']);
        // Given to another role than its owner: an agreement of its own, whoever the role is.
        $this->assertTrue($changes['alter function public.changed()']['security']);

        // SECURITY DEFINER: PUBLIC is revoked and never granted again, and the change is a security one.
        $this->assertSame([
            'CREATE OR REPLACE FUNCTION public.sudo() SECURITY DEFINER',
            'revoke all on function public.sudo() from public',
            'grant execute on function public.sudo() to "app_role"',
        ], $changes['add function public.sudo()']['statements']);
        $this->assertTrue($changes['add function public.sudo()']['security']);

        // An ordinary function keeps what the branch says, PUBLIC included.
        $this->assertSame([
            'CREATE OR REPLACE FUNCTION public.fresh()',
            'revoke all on function public.fresh() from public',
            'grant execute on function public.fresh() to public',
        ], $changes['add function public.fresh()']['statements']);
        $this->assertFalse($changes['add function public.fresh()']['security']);

        // A function that policies call decides who sees the rows.
        $this->assertTrue($changes['alter function public.is_member(integer)']['security']);

        // Rights alone changed: still a change, and a security one when it opens to everybody.
        $this->assertSame(['grant execute on function public.same() to "anon"'], $changes['add grant public.same() anon:EXECUTE']['statements']);
        $this->assertTrue($changes['add grant public.same() anon:EXECUTE']['security']);
        $this->assertSame(['revoke execute on function public.same() from "old_role"'], $changes['drop grant public.same() old_role:EXECUTE']['statements']);
        $this->assertSame(['grant execute on procedure public.closed() to "app_role"'], $changes['add grant public.closed() app_role:EXECUTE']['statements']);
        $this->assertCount(7, $changes);

        // A copy restored without privileges gets the rights of the snapshot back.
        $this->assertSame([
            'revoke all on function public.changed() from public',
            'grant execute on function public.changed() to "app_role"',
            'revoke all on function public.same() from public',
            'grant execute on function public.same() to "anon"',
            'revoke all on procedure public.closed() from public',
            'grant execute on procedure public.closed() to "app_role"',
            'grant execute on function public.sudo() to "app_role"',
        ], (new BranchDiff)->grants($branch));
    }

    public function test_a_branch_of_another_project_is_never_dropped_by_this_one(): void
    {
        $this->signIn();
        $this->branches('POST', '', ['name' => 'feature-a'])->assertCreated();
        DatabaseBranch::query()->update(['project_ref' => 'someoneelse', 'expires_at' => now()->subDay()]);

        // Single mode prunes its own branches only.
        $this->assertSame(0, $this->app->make(BranchManager::class)->prune());
        $this->assertCount(1, $this->cluster->databases);

        $this->expectException(BranchException::class);
        $this->app->make(BranchManager::class)->diff(DatabaseBranch::query()->firstOrFail());
    }

    private function signIn(): User
    {
        $admin = $this->makeUser('admin');
        $this->device = $this->browserLogin($admin);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function branches(string $method, string $path = '', array $data = []): TestResponse
    {
        return $this->send($this->device, $method, self::URL.$path, $data);
    }
}
