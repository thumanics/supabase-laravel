<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Platform\Provisioning\ArtisanProjectMigrator;
use App\Platform\Provisioning\PostgresDatabaseProvisioner;
use App\Platform\Provisioning\ProjectNames;
use App\Platform\Provisioning\ProvisioningException;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectUserGuard;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Tests\TestCase;
use Throwable;

/**
 * The real statements, against the local cluster of the tests only: a
 * database and two roles with unique names are created and ALL dropped in
 * tearDown. Skipped when the role of the tests cannot create databases and
 * roles (the logic is then covered by ProjectProvisioningTest, with a fake).
 *
 * No RefreshDatabase: CREATE DATABASE refuses a transaction, and nothing here
 * touches the tables of the application.
 */
class PostgresDatabaseProvisionerTest extends TestCase
{
    private string $name = '';

    private string $other = '';

    private bool $ready = false;

    protected function setUp(): void
    {
        parent::setUp();

        // The administration connection is the test connection, whatever the
        // environment says: nothing is ever created on another server.
        $test = (array) config('database.connections.'.config('database.default'));
        config(['database.connections.'.PostgresDatabaseProvisioner::CONNECTION => $test]);

        if (! empty($test['url']) || ! in_array((string) ($test['host'] ?? ''), ['127.0.0.1', 'localhost', '::1'], true) || (string) env('DB_DATABASE') !== (string) ($test['database'] ?? '')) {
            $this->markTestSkipped('The database of the tests is not the local one of phpunit.xml: no database or role is created.');
        }

        try {
            $capable = $this->provisioner()->capable();
        } catch (Throwable) {
            $capable = false;
        }

        if (! $capable) {
            $this->markTestSkipped('The role of the tests has neither CREATEDB nor CREATEROLE: real provisioning is not exercised (see ProjectProvisioningTest for the logic).');
        }

        $ref = ProjectNames::randomRef();
        $this->name = 'pt_'.$ref;
        $this->other = 'pt_other_'.$ref;
        $this->ready = true;
    }

    protected function tearDown(): void
    {
        if ($this->ready) {
            $pdo = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo();

            foreach ([
                "drop database if exists \"{$this->name}\" with (force)",
                "drop role if exists \"{$this->name}\"",
                "drop role if exists \"{$this->other}\"",
            ] as $statement) {
                try {
                    $pdo->exec($statement);
                } catch (Throwable $e) {
                    fwrite(STDERR, "\nCleanup failed ({$statement}): ".$e->getMessage()."\n");
                }
            }

            DB::purge(PostgresDatabaseProvisioner::CONNECTION);
        }

        parent::tearDown();
    }

    private function provisioner(): PostgresDatabaseProvisioner
    {
        return $this->app->make(PostgresDatabaseProvisioner::class);
    }

    private function connect(string $database, string $user, string $password): PDO
    {
        $connection = (array) config('database.connections.'.PostgresDatabaseProvisioner::CONNECTION);

        return new PDO("pgsql:host={$connection['host']};port={$connection['port']};dbname={$database}", $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    private function verifierMatches(string $role, string $password): bool
    {
        $statement = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo()->prepare('select rolpassword from pg_catalog.pg_authid where rolname = ?');
        $statement->execute([$role]);
        $stored = (string) $statement->fetchColumn();

        $this->assertStringNotContainsString($password, $stored);
        $this->assertSame(1, preg_match('/^SCRAM-SHA-256\$(\d+):([^$]+)\$([^:]+):(.+)$/', $stored, $m), 'a SCRAM verifier is stored');

        $salted = hash_pbkdf2('sha256', $password, (string) base64_decode($m[2], true), (int) $m[1], 32, true);

        return hash_equals((string) base64_decode($m[3], true), hash('sha256', hash_hmac('sha256', 'Client Key', $salted, true), true))
            && hash_equals((string) base64_decode($m[4], true), hash_hmac('sha256', 'Server Key', $salted, true));
    }

    public function test_a_role_and_a_database_are_created_closed_to_the_others_idempotent_and_dropped(): void
    {
        $provisioner = $this->provisioner();
        $password = bin2hex(random_bytes(24));

        $this->assertFalse($provisioner->roleExists($this->name));
        $this->assertFalse($provisioner->databaseExists($this->name));

        $provisioner->ensureRole($this->name, $password);
        $provisioner->ensureDatabase($this->name, $this->name);
        $admin = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo();
        $extensions = $admin->query("select name from pg_available_extensions where name = 'pgcrypto'")->fetchAll(PDO::FETCH_COLUMN);
        $provisioner->secureDatabase($this->name, $this->name, ['anon', 'authenticated', 'service_role', 'no_such_role_'.$this->name], $extensions);

        $this->assertTrue($provisioner->roleExists($this->name));
        $this->assertTrue($provisioner->databaseExists($this->name));
        $this->assertFalse($provisioner->publicCanConnect($this->name));
        $this->assertSame([$this->name], $provisioner->databasesOwnedBy($this->name));
        $this->assertSame([], $provisioner->databasesOwnedBy($this->other));

        // The role logs in with its password, into its own database, without any cluster privilege.
        $pdo = $this->connect($this->name, $this->name, $password);
        $row = $pdo->query('select current_user as u, current_database() as d, rolsuper, rolcreatedb, rolcreaterole, rolbypassrls from pg_roles where rolname = current_user')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([$this->name, $this->name, false, false, false, false], [$row['u'], $row['d'], $row['rolsuper'], $row['rolcreatedb'], $row['rolcreaterole'], $row['rolbypassrls']]);
        $pdo->exec('create table probe (id int)');
        // The extension was created inside the new database by the administration role.
        $this->assertSame($extensions, $pdo->query("select extname from pg_extension where extname = 'pgcrypto'")->fetchAll(PDO::FETCH_COLUMN));
        // In the schema `extensions` the role owns, on the search_path of the database (Supabase's layout).
        $this->assertSame(
            $extensions === [] ? [] : ['extensions'],
            $pdo->query("select n.nspname from pg_extension e join pg_namespace n on n.oid = e.extnamespace where e.extname = 'pgcrypto'")->fetchAll(PDO::FETCH_COLUMN),
        );
        $this->assertSame($this->name, $pdo->query("select pg_get_userbyid(nspowner) from pg_namespace where nspname = 'extensions'")->fetchColumn());
        $this->assertSame('"$user", public, extensions', $pdo->query('show search_path')->fetchColumn());
        $pdo = null;

        // Member of the cluster roles that exist: this is why no project is
        // created while another database of the registry is open to PUBLIC.
        foreach ($admin->query("select rolname from pg_roles where rolname in ('anon', 'authenticated', 'service_role')")->fetchAll(PDO::FETCH_COLUMN) as $group) {
            $this->assertTrue((bool) $admin->query("select pg_has_role('{$this->name}', '{$group}', 'MEMBER')")->fetchColumn());
        }

        // Another unprivileged role is refused by the closed database.
        $otherPassword = bin2hex(random_bytes(24));
        $provisioner->ensureRole($this->other, $otherPassword);

        try {
            $this->connect($this->name, $this->other, $otherPassword);
            $this->fail('A foreign role connected to the database of the project.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('permission denied', $e->getMessage());
        }

        // What the cluster stores is the SCRAM verifier of that very password
        // (the local cluster trusts every login, so a wrong password proves nothing).
        $this->assertTrue($this->verifierMatches($this->name, $password));
        $this->assertFalse($this->verifierMatches($this->name, 'wrong-'.$password));

        // Again: nothing recreated, the password follows the registry.
        $rotated = bin2hex(random_bytes(24));
        $provisioner->ensureRole($this->name, $rotated);
        $provisioner->ensureDatabase($this->name, $this->name);
        $provisioner->secureDatabase($this->name, $this->name, [], []);
        $this->assertTrue($this->verifierMatches($this->name, $rotated));
        $this->assertFalse($this->verifierMatches($this->name, $password));
        $pdo = $this->connect($this->name, $this->name, $rotated);
        $this->assertSame(0, (int) $pdo->query('select count(*) from probe')->fetchColumn(), 'the database was not recreated');
        $pdo = null;

        // A database owned by someone else is neither adopted nor dropped.
        foreach (['ensureDatabase', 'dropDatabase'] as $method) {
            try {
                $provisioner->{$method}($this->name, $this->other);
                $this->fail("{$method} accepted a database it does not own.");
            } catch (ProvisioningException $e) {
                $this->assertSame('database_foreign', $e->reason);
            }
        }

        $this->assertTrue($provisioner->databaseExists($this->name));

        $provisioner->dropDatabase($this->name, $this->name);
        $provisioner->dropRole($this->name);
        $provisioner->dropRole($this->other);
        $provisioner->dropDatabase($this->name, $this->name);
        $provisioner->dropRole($this->name);

        $this->assertFalse($provisioner->databaseExists($this->name));
        $this->assertFalse($provisioner->roleExists($this->name));
        $this->assertFalse($provisioner->roleExists($this->other));
    }

    /**
     * The timeouts of the RLS roles (`rls.role_timeouts`) are recorded for
     * the new database only, again on a second run without a duplicate.
     */
    public function test_the_role_timeouts_are_recorded_for_the_database_of_the_project(): void
    {
        $provisioner = $this->provisioner();
        $provisioner->ensureRole($this->name, bin2hex(random_bytes(24)));
        $provisioner->ensureDatabase($this->name, $this->name);

        $admin = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo();
        $settings = function () use ($admin): array {
            $statement = $admin->prepare(<<<'SQL'
                select r.rolname, array_to_string(s.setconfig, ',') as config
                from pg_db_role_setting s
                join pg_roles r on r.oid = s.setrole
                join pg_database d on d.oid = s.setdatabase
                where d.datname = ?
                order by r.rolname
                SQL);
            $statement->execute([$this->name]);

            return $statement->fetchAll(PDO::FETCH_KEY_PAIR);
        };

        $provisioner->secureDatabase($this->name, $this->name, ['anon', 'authenticated', 'service_role'], []);
        $provisioner->secureDatabase($this->name, $this->name, ['anon', 'authenticated', 'service_role'], []);

        $expected = [];
        foreach ($admin->query("select rolname from pg_roles where rolname in ('anon', 'authenticated') order by rolname")->fetchAll(PDO::FETCH_COLUMN) as $role) {
            $expected[$role] = 'statement_timeout='.['anon' => '3s', 'authenticated' => '8s'][$role];
        }

        $this->assertSame($expected, $settings());
    }

    /**
     * The real migrator, once: the migrations of the application run inside
     * the new database, under the unprivileged role of the project.
     */
    public function test_the_migrations_run_inside_a_new_project_database_under_its_own_role(): void
    {
        config(['projects.mode' => 'registry']);
        $provisioner = $this->provisioner();
        $password = bin2hex(random_bytes(24));
        $admin = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo();
        $extensions = $admin->query("select name from pg_available_extensions where name in ('vector', 'pgcrypto', 'citext', 'pg_trgm', 'unaccent', 'btree_gin', 'btree_gist')")->fetchAll(PDO::FETCH_COLUMN);

        $provisioner->ensureRole($this->name, $password);
        $provisioner->ensureDatabase($this->name, $this->name);
        $provisioner->secureDatabase($this->name, $this->name, ['anon', 'authenticated', 'service_role'], $extensions);

        $connection = (array) config('database.connections.'.config('database.default'));
        $context = $this->app->make(ProjectContext::class);
        $before = $context->base()->dbName;

        $project = new Project(
            id: 999, ref: substr($this->name, 3), name: 'Real', status: Project::STATUS_ACTIVE,
            dbHost: (string) $connection['host'], dbPort: (string) $connection['port'],
            dbName: $this->name, dbUsername: $this->name, dbPassword: $password,
            limits: ['max_users' => 1000],
        );

        try {
            $last = $this->app->make(ArtisanProjectMigrator::class)->migrate($project);
        } finally {
            $this->assertSame(0, $context->depth());
            $this->assertSame($before, config('database.connections.'.config('database.default').'.database'));
        }

        $this->assertNotNull($last);
        $pdo = $this->connect($this->name, $this->name, $password);
        $this->assertSame($last, $pdo->query('select migration from migrations order by id desc limit 1')->fetchColumn());
        $this->assertSame($this->name, $pdo->query("select tableowner from pg_tables where schemaname = 'public' and tablename = 'users'")->fetchColumn());

        // The limit of accounts was put in place by the unprivileged role, and its database enforces it:
        // the trigger counts every account (not what a policy would show) and refuses before anything else.
        $this->assertSame(1000, (int) $pdo->query("select value from _platform.limits where key = 'max_users'")->fetchColumn());
        $state = static function (PDO $pdo): string {
            try {
                $pdo->exec('insert into users default values');
            } catch (PDOException $e) {
                return (string) $e->getCode();
            }

            return 'inserted';
        };
        $users = (int) $pdo->query('select count(*) from users')->fetchColumn();
        $pdo->exec("update _platform.limits set value = {$users} where key = 'max_users'");
        $this->assertSame(ProjectUserGuard::SQLSTATE, $state($pdo), 'at the limit: refused by the trigger');
        $pdo->exec('update _platform.limits set value = '.($users + 1)." where key = 'max_users'");
        $this->assertNotSame(ProjectUserGuard::SQLSTATE, $state($pdo), 'under the limit: the trigger lets the insert go on');
        $pdo = null;
    }

    public function test_identifiers_are_checked_privileged_roles_refused_and_errors_hold_no_password(): void
    {
        $provisioner = $this->provisioner();
        $password = bin2hex(random_bytes(24));

        foreach (['x"; drop database app_test; --', 'Upper', '', 'with space', str_repeat('a', 64)] as $bad) {
            foreach ([fn () => $provisioner->ensureRole($bad, $password), fn () => $provisioner->ensureDatabase($bad, $this->name), fn () => $provisioner->dropDatabase($bad, $this->name), fn () => $provisioner->dropRole($bad)] as $call) {
                try {
                    $call();
                    $this->fail('Identifier accepted: '.$bad);
                } catch (ProvisioningException $e) {
                    $this->assertSame('invalid_identifier', $e->reason);
                    $this->assertStringNotContainsString($password, $e->getMessage());
                }
            }
        }

        // The role of the tests itself (a superuser) is never altered nor dropped.
        $admin = (string) config('database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.username');

        foreach ([fn () => $provisioner->ensureRole($admin, $password), fn () => $provisioner->dropRole($admin)] as $call) {
            try {
                $call();
                $this->fail('A privileged role was touched.');
            } catch (ProvisioningException $e) {
                $this->assertSame('role_privileged', $e->reason);
            }
        }

        // The database of the tests is not owned by a project role.
        try {
            $provisioner->dropDatabase((string) config('database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.database'), $this->name);
            $this->fail('A foreign database was dropped.');
        } catch (ProvisioningException $e) {
            $this->assertSame('database_foreign', $e->reason);
        }

        // A statement that fails says why without its text: the owner does not exist.
        try {
            $provisioner->ensureDatabase($this->name, $this->other);
            $this->fail('Created a database for a role that does not exist.');
        } catch (ProvisioningException $e) {
            $this->assertSame('create_database', $e->reason);
            $this->assertStringNotContainsString('create database', strtolower($e->getMessage()));
        }

        $this->assertFalse($provisioner->databaseExists($this->name));
        $this->assertStringStartsWith('SCRAM-SHA-256$4096:', PostgresDatabaseProvisioner::scramVerifier($password));
        $this->assertStringNotContainsString($password, PostgresDatabaseProvisioner::scramVerifier($password));
    }

    /**
     * Builds a provisioner whose view of the other databases of the cluster
     * is given: the real cluster of the tests has `postgres` and `template1`
     * open to PUBLIC, which is exactly what makes the grant refuse.
     *
     * @param  list<string>  $exposed
     */
    private function provisionerSeeing(array $exposed): PostgresDatabaseProvisioner
    {
        return new class($this->app->make('db'), $this->app->make('config'), $exposed) extends PostgresDatabaseProvisioner
        {
            /** @param  list<string>  $exposed */
            public function __construct(DatabaseManager $db, Config $config, private readonly array $exposed)
            {
                parent::__construct($db, $config);
            }

            protected function connectableElsewhere(string $database, string $role): array
            {
                return $this->exposed;
            }
        };
    }

    private function isMemberOfReadOnlyRole(string $role): bool
    {
        $admin = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo();

        return (bool) $admin->query("select pg_has_role('{$role}', 'supabase_read_only_user', 'MEMBER') where exists (select 1 from pg_roles where rolname = 'supabase_read_only_user')")->fetchColumn();
    }

    public function test_an_extension_named_with_public_stays_in_public_for_the_copy_of_such_a_database(): void
    {
        $provisioner = $this->provisioner();
        $password = bin2hex(random_bytes(24));
        $provisioner->ensureRole($this->name, $password);
        $provisioner->ensureDatabase($this->name, $this->name);
        $provisioner->secureDatabase($this->name, $this->name, ['anon', 'authenticated', 'service_role'], ['public.pgcrypto']);

        $pdo = $this->connect($this->name, $this->name, $password);
        $this->assertSame('public', $pdo->query("select extnamespace::regnamespace::text from pg_extension where extname = 'pgcrypto'")->fetchColumn());
        $this->assertTrue((bool) $pdo->query("select has_schema_privilege('authenticated', 'extensions', 'USAGE')")->fetchColumn());
        $pdo = null;
    }

    public function test_the_read_only_role_is_never_granted_to_a_role_that_can_open_another_database(): void
    {
        $provisioner = $this->provisioner();
        $provisioner->ensureRole($this->name, bin2hex(random_bytes(24)));
        $provisioner->ensureDatabase($this->name, $this->name);
        $provisioner->secureDatabase($this->name, $this->name, [], []);

        $this->assertFalse($this->provisionerSeeing(['postgres'])->grantReadOnlyRole($this->name, $this->name));
        $this->assertFalse($this->isMemberOfReadOnlyRole($this->name));

        $admin = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo();
        $open = $admin->query("select count(*) from pg_database where datallowconn and datname <> '{$this->name}' and has_database_privilege('{$this->name}', oid, 'CONNECT')")->fetchColumn();
        $granted = $provisioner->grantReadOnlyRole($this->name, $this->name);

        $this->assertSame((int) $open === 0 && $granted, $this->isMemberOfReadOnlyRole($this->name), 'a grant happens exactly when no other database is open to the role');

        if ((int) $open > 0) {
            $this->assertFalse($granted, 'the real cluster still lets the role open another database: refused');
        }
    }

    public function test_the_read_only_role_is_granted_to_a_closed_role_and_goes_with_it(): void
    {
        $provisioner = $this->provisionerSeeing([]);
        $password = bin2hex(random_bytes(24));
        $provisioner->ensureRole($this->name, $password);
        $provisioner->ensureDatabase($this->name, $this->name);
        $provisioner->secureDatabase($this->name, $this->name, [], []);

        if (! $provisioner->grantReadOnlyRole($this->name, $this->name)) {
            $this->markTestSkipped('The role of the tests may not create or grant supabase_read_only_user (a superuser is needed).');
        }

        $this->assertTrue($this->isMemberOfReadOnlyRole($this->name));
        $this->assertTrue($provisioner->grantReadOnlyRole($this->name, $this->name), 'idempotent');

        $admin = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo();

        if ((int) $admin->query("select current_setting('server_version_num')::int")->fetchColumn() >= 160000) {
            $flags = $admin->query("select inherit_option, set_option from pg_auth_members m join pg_roles r on r.oid = m.roleid join pg_roles u on u.oid = m.member where r.rolname = 'supabase_read_only_user' and u.rolname = '{$this->name}'")->fetch(PDO::FETCH_ASSOC);
            $this->assertSame([false, true], [(bool) $flags['inherit_option'], (bool) $flags['set_option']]);

            $pdo = $this->connect($this->name, $this->name, $password);
            $pdo->exec('create table probe (id int)');
            $pdo->exec('begin');
            $pdo->exec('set local role supabase_read_only_user');
            $this->assertSame('supabase_read_only_user', $pdo->query('select current_user')->fetchColumn());
            $pdo->exec('rollback');
            $pdo = null;
        }

        $provisioner->dropDatabase($this->name, $this->name);
        $provisioner->dropRole($this->name);

        $this->assertFalse($provisioner->roleExists($this->name));
    }

    public function test_a_privileged_role_never_receives_the_read_only_role(): void
    {
        $admin = (string) config('database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.username');

        $this->assertFalse($this->provisionerSeeing([])->grantReadOnlyRole($this->name, $admin));
        $this->assertFalse($this->provisionerSeeing([])->grantReadOnlyRole('Bad Name', $this->name));
    }
}
