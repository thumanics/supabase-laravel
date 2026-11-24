<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectDomain;
use App\Models\Platform\ProjectOperation;
use App\Platform\Provisioning\PostgresDatabaseProvisioner;
use App\Platform\Provisioning\ProjectNames;
use App\Platform\Provisioning\ProjectSeeder;
use App\Projects\Auth\ProjectKeyManager;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectSecrets;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PDO;
use Throwable;

/**
 * The reference data and the first administrator of a project on a REAL
 * project database of the local cluster of the tests: a database and a role
 * named `pt_<ref>` are created as provisioning creates them, migrated and
 * seeded by `projects:migrate` (the real migrator, the real seeder), and
 * dropped in tearDown. The other project of the test uses the database of the
 * tests, so the two really are two databases.
 *
 * `projects:create` itself is not run here: it refuses the role of the tests
 * as administration role and a cluster whose databases are open, which is
 * what a test cluster is. Its steps are covered by ProjectSeedStepTest.
 *
 * Entering a project whose database is not the one of the tests purges the
 * default connection, which carries the transaction of the test: rejoin()
 * puts it back on that transaction each time the project was entered, so
 * nothing is ever committed to the database of the tests.
 */
class ProjectFirstAdminRealTest extends PlatformApiTestCase
{
    private const HOST = 'real-a.projects.test';

    private const OTHER_HOST = 'real-b.projects.test';

    private const EMAIL = 'owner@customer.test';

    /** @var list<string> the references created */
    private array $refs = [];

    private bool $ready = false;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $test = (array) config('database.connections.'.config('database.default'));

        config([
            // The administration connection is the test connection: nothing is ever created on another server.
            'database.connections.'.PostgresDatabaseProvisioner::CONNECTION => $test,
            'projects.provisioning.name_prefix' => 'pt_',
        ]);

        if (! empty($test['url']) || ! in_array((string) ($test['host'] ?? ''), ['127.0.0.1', 'localhost', '::1'], true) || (string) env('DB_DATABASE') !== (string) ($test['database'] ?? '')) {
            $this->markTestSkipped('The database of the tests is not the local one of phpunit.xml: no database or role is created.');
        }

        try {
            $capable = $this->cluster()->capable();
        } catch (Throwable) {
            $capable = false;
        }

        if (! $capable) {
            $this->markTestSkipped('The role of the tests has neither CREATEDB nor CREATEROLE: see ProjectAdministratorTest for the logic.');
        }

        $this->ready = true;
    }

    protected function tearDown(): void
    {
        if ($this->ready) {
            $this->rejoin();
            $pdo = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo();

            foreach ($this->refs as $ref) {
                foreach (['drop database if exists "pt_'.$ref.'" with (force)', 'drop role if exists "pt_'.$ref.'"'] as $statement) {
                    try {
                        $pdo->exec($statement);
                    } catch (Throwable $e) {
                        fwrite(STDERR, "\nCleanup failed ({$statement}): ".$e->getMessage()."\n");
                    }
                }
            }

            DB::purge(PostgresDatabaseProvisioner::CONNECTION);
        }

        parent::tearDown();
    }

    private function cluster(): PostgresDatabaseProvisioner
    {
        return $this->app->make(PostgresDatabaseProvisioner::class);
    }

    /**
     * The default connection back on the connection (and the transaction) of
     * the test, after a project with a database of its own was entered.
     */
    private function rejoin(): void
    {
        $platform = DB::connection('platform');
        $pdo = $platform->getPdo();
        $default = DB::connection();

        if ($default->getRawPdo() === $pdo) {
            return;
        }

        $default->setPdo($pdo)->setReadPdo($pdo);

        $level = $platform->transactionLevel();
        (function (int $level): void {
            $this->transactions = $level;
        })->call($default, $level);
    }

    /** A project as provisioning builds it: its own role, its own closed database, nothing in it yet. */
    private function project(): PlatformProject
    {
        $ref = ProjectNames::randomRef();
        $this->refs[] = $ref;
        $name = 'pt_'.$ref;
        $password = bin2hex(random_bytes(16));
        $connection = (array) config('database.connections.'.PostgresDatabaseProvisioner::CONNECTION);
        $extensions = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo()
            ->query("select name from pg_available_extensions where name in ('vector', 'pgcrypto', 'citext', 'pg_trgm', 'unaccent', 'btree_gin', 'btree_gist')")
            ->fetchAll(PDO::FETCH_COLUMN);

        $this->cluster()->ensureRole($name, $password);
        $this->cluster()->ensureDatabase($name, $name);
        $this->cluster()->secureDatabase($name, $name, ['anon', 'authenticated', 'service_role'], $extensions);

        $project = PlatformProject::query()->create([
            'ref' => $ref,
            'name' => 'Real project',
            'status' => 'active',
            'db_host' => (string) $connection['host'],
            'db_port' => (string) $connection['port'],
            'db_name' => $name,
            'db_username' => $name,
            'db_password' => $password,
        ]);
        ProjectDomain::query()->create(['project_id' => $project->id, 'host' => self::HOST, 'is_primary' => true]);
        $this->giveKeyring($project);

        return $project;
    }

    private function giveKeyring(PlatformProject $project): void
    {
        app(ProjectSecrets::class)->put($project->id, ProjectSecrets::JWT_KEYS, app(ProjectKeyManager::class)->newKeyring());
    }

    private function connect(PlatformProject $project): PDO
    {
        return new PDO("pgsql:host={$project->db_host};port={$project->db_port};dbname={$project->db_name}", $project->db_username, (string) $project->db_password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    /**
     * Every table of the reference data, counted, with the pairs role /
     * permission and the newest change of the rows a replay could rewrite.
     *
     * @return array<string, mixed>
     */
    private function referenceData(PlatformProject $project): array
    {
        $pdo = $this->connect($project);
        $data = [];

        foreach (['roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'categories', 'menus', 'countries', 'languages', 'language_lines', 'preferences', 'users'] as $table) {
            $data[$table] = (int) $pdo->query("select count(*) from \"{$table}\"")->fetchColumn();
        }

        $data['pairs'] = (string) $pdo->query("select coalesce(string_agg(role_id || ':' || permission_id, ',' order by role_id, permission_id), '') from role_has_permissions")->fetchColumn();
        $data['role_names'] = (string) $pdo->query("select string_agg(name, ',' order by name) from roles")->fetchColumn();

        return $data;
    }

    private function artisan2(string $command, array $parameters): array
    {
        $exit = Artisan::call($command, $parameters);
        $output = Artisan::output();
        $this->rejoin();

        return [$exit, $output.ProjectOperation::query()->latest('id')->value('error')];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    private function at(string $host, string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('api');

        try {
            return $this->atHost($host)->json($method, $uri, $data, $headers);
        } finally {
            $this->rejoin();
        }
    }

    private function token(string $host, string $email, string $password): TestResponse
    {
        return $this->at($host, 'POST', '/auth/v1/token?grant_type=password', ['email' => $email, 'password' => $password, 'device_name' => 'tests']);
    }

    public function test_a_real_project_gets_its_reference_data_then_its_first_administrator(): void
    {
        // What would make DatabaseSeeder create the admin of the installation.
        config(['services.admin.email' => 'installation-admin@example.test', 'services.admin.password' => 'Installation-Admin-1!']);

        $project = $this->project();
        $other = $this->registerProject('b', self::OTHER_HOST);
        $this->giveKeyring($other);

        // A project created before the `seed` step: its migration brings the tables, then the reference data.
        [$exit, $output] = $this->artisan2('projects:migrate', ['ref' => $project->ref]);
        $this->assertSame(0, $exit, $output);

        $operation = ProjectOperation::query()->where('project_id', $project->id)->where('type', 'migrate')->latest('id')->firstOrFail();
        $this->assertSame(['done', 'seed'], [$operation->status, $operation->step]);

        $seeded = $this->referenceData($project);
        $this->assertSame('admin,user', $seeded['role_names']);
        $this->assertSame(4, $seeded['permissions']);
        $this->assertSame(5, $seeded['role_has_permissions'], 'admin holds the four permissions, user one');
        $this->assertSame(5, $seeded['categories']);
        $this->assertGreaterThan(20, $seeded['menus']);
        $this->assertGreaterThan(100, $seeded['countries']);
        $this->assertSame(3, $seeded['languages']);
        $this->assertGreaterThan(0, $seeded['language_lines']);
        $this->assertGreaterThan(0, $seeded['preferences']);
        $this->assertSame(0, $seeded['users'], 'no account: neither the admin of the installation nor demonstration users');
        $this->assertSame($project->db_username, $this->connect($project)->query("select tableowner from pg_tables where schemaname = 'public' and tablename = 'roles'")->fetchColumn());

        // The database of the tests received nothing.
        $this->assertSame(0, DB::table('roles')->count());

        // Replayed by a migration (nothing to do), then by the step itself (everything written again): no change.
        [$exit, $output] = $this->artisan2('projects:migrate', ['ref' => $project->ref]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($seeded, $this->referenceData($project));

        $this->assertTrue($this->app->make(ProjectSeeder::class)->seed($this->app->make(ProjectRegistry::class)->toProject($project->refresh()->unsetRelations())));
        $this->rejoin();
        $this->assertSame($seeded, $this->referenceData($project));

        // Its first administrator.
        [$exit, $output] = $this->artisan2('projects:admin:create', ['ref' => $project->ref, 'email' => self::EMAIL, '--name' => 'Awa Ndiaye']);
        $this->assertSame(0, $exit, $output);
        $this->assertSame(1, preg_match('/^([A-Za-z0-9]{24})\s*$/m', $output, $match), $output);
        $password = $match[1];
        $this->assertStringContainsString(self::HOST, $output);

        $pdo = $this->connect($project);
        $this->assertSame([self::EMAIL], $pdo->query('select email from users')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertNotNull($pdo->query('select email_verified_at from users')->fetchColumn());
        $this->assertSame('admin', $pdo->query("select r.name from model_has_roles m join roles r on r.id = m.role_id join users u on u.id = m.model_id where u.email = '".self::EMAIL."'")->fetchColumn());
        $this->assertSame(0, DB::table('users')->count(), 'not an account of the other database');

        // It obtains a token on the host of its project, and that token is its project's.
        $token = (string) $this->token(self::HOST, self::EMAIL, $password)->assertOk()->assertJsonPath('user.email', self::EMAIL)->json('access_token');
        $this->assertNotSame('', $token);
        $claims = json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
        $this->assertSame($project->ref, $claims['ref']);
        $this->at(self::HOST, 'GET', '/auth/v1/user', [], ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('user.email', self::EMAIL);

        // On the host of another project: unknown account, refused token.
        $refused = $this->token(self::OTHER_HOST, self::EMAIL, $password);
        $this->assertContains($refused->getStatusCode(), [400, 401, 403, 422], (string) $refused->getContent());
        $refused->assertJsonMissingPath('access_token');
        $this->at(self::OTHER_HOST, 'GET', '/auth/v1/user', [], ['Authorization' => 'Bearer '.$token])->assertUnauthorized();

        // The same e-mail a second time: refused, the account keeps its password.
        [$exit, $output] = $this->artisan2('projects:admin:create', ['ref' => $project->ref, 'email' => strtoupper(self::EMAIL)]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('already has this e-mail', $output);
        $this->assertSame(1, (int) $this->connect($project)->query('select count(*) from users')->fetchColumn());
        $this->token(self::HOST, self::EMAIL, $password)->assertOk();

        // The transaction of the test is still the one of the default connection.
        $this->assertSame(DB::connection('platform')->getPdo(), DB::connection()->getPdo());
        $this->assertGreaterThan(0, DB::connection()->transactionLevel());
    }
}
