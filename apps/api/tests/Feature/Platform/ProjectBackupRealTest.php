<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectDomain;
use App\Models\Platform\ProjectOperation;
use App\Platform\Backup\PgDumper;
use App\Platform\Backup\ProjectBackups;
use App\Platform\Provisioning\PostgresDatabaseProvisioner;
use App\Platform\Provisioning\ProjectNames;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * The real tools (pg_dump, pg_restore) and the real statements, against the
 * local cluster of the tests only: two project databases with unique names
 * (`pt_<ref>`) and their roles are created, one is backed up and restored,
 * and EVERYTHING is dropped in tearDown (the retired and temporary databases
 * of the restore included). Skipped when the tools are missing or when the
 * role of the tests cannot create databases and roles: ProjectBackupTest
 * covers the logic with fakes.
 *
 * The registry rows live in the transaction of the test; the databases are
 * created through the administration connection, a connection of its own.
 */
class ProjectBackupRealTest extends PlatformApiTestCase
{
    private const LARAGON = 'C:\\laragon\\bin\\postgresql\\postgresql-17.6.1\\bin';

    /** @var list<string> the references created */
    private array $refs = [];

    private bool $ready = false;

    private string $storageRoot = '';

    protected function setUp(): void
    {
        parent::setUp();

        $test = (array) config('database.connections.'.config('database.default'));
        $this->storageRoot = storage_path('framework/testing/backups-'.bin2hex(random_bytes(6)));

        config([
            // The administration connection is the test connection: nothing is ever created on another server.
            'database.connections.'.PostgresDatabaseProvisioner::CONNECTION => $test,
            'projects.provisioning.name_prefix' => 'pt_',
            'projects.storage_base_root' => $this->storageRoot,
        ]);

        if (! $this->app->make(PgDumper::class)->available() && is_dir(self::LARAGON)) {
            config(['projects.backup.bin_path' => self::LARAGON]);
        }

        if (! empty($test['url']) || ! in_array((string) ($test['host'] ?? ''), ['127.0.0.1', 'localhost', '::1'], true) || (string) env('DB_DATABASE') !== (string) ($test['database'] ?? '')) {
            $this->markTestSkipped('The database of the tests is not the local one of phpunit.xml: no database or role is created.');
        }

        if (! $this->app->make(PgDumper::class)->available()) {
            $this->markTestSkipped('pg_dump / pg_restore are not installed: see ProjectBackupTest for the logic.');
        }

        try {
            $capable = $this->cluster()->capable();
        } catch (Throwable) {
            $capable = false;
        }

        if (! $capable) {
            $this->markTestSkipped('The role of the tests has neither CREATEDB nor CREATEROLE.');
        }

        $this->ready = true;
    }

    protected function tearDown(): void
    {
        if ($this->ready) {
            $pdo = DB::connection(PostgresDatabaseProvisioner::CONNECTION)->getPdo();

            foreach ($this->refs as $ref) {
                $statement = $pdo->prepare('select datname from pg_catalog.pg_database where datname like ?');
                $statement->execute(['pt\\_'.$ref.'%']);

                foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $database) {
                    $this->cleanup($pdo, 'drop database if exists "'.$database.'" with (force)');
                }

                $this->cleanup($pdo, 'drop role if exists "pt_'.$ref.'"');
            }

            DB::purge(PostgresDatabaseProvisioner::CONNECTION);
        }

        (new Filesystem)->deleteDirectory($this->storageRoot);

        parent::tearDown();
    }

    private function cleanup(PDO $pdo, string $statement): void
    {
        try {
            $pdo->exec($statement);
        } catch (Throwable $e) {
            fwrite(STDERR, "\nCleanup failed ({$statement}): ".$e->getMessage()."\n");
        }
    }

    private function cluster(): PostgresDatabaseProvisioner
    {
        return $this->app->make(PostgresDatabaseProvisioner::class);
    }

    /** A provisioned project: its own role, its own closed database, one table with one row. */
    private function project(string $host, string $content): PlatformProject
    {
        $ref = ProjectNames::randomRef();
        $this->refs[] = $ref;
        $name = 'pt_'.$ref;
        $password = bin2hex(random_bytes(16));
        $connection = (array) config('database.connections.'.PostgresDatabaseProvisioner::CONNECTION);

        $this->cluster()->ensureRole($name, $password);
        $this->cluster()->ensureDatabase($name, $name);
        $this->cluster()->secureDatabase($name, $name, [], []);

        $project = PlatformProject::query()->create([
            'ref' => $ref,
            'name' => 'Project '.$host,
            'status' => 'active',
            'db_host' => (string) $connection['host'],
            'db_port' => (string) $connection['port'],
            'db_name' => $name,
            'db_username' => $name,
            'db_password' => $password,
        ]);
        ProjectDomain::query()->create(['project_id' => $project->id, 'host' => $host, 'is_primary' => true]);

        $pdo = $this->connect($project);
        $pdo->exec('create table notes (id serial primary key, body text not null)');
        $pdo->exec("comment on table notes is 'kept by the restore'");
        // What a project database really holds: rights for the shared roles and row policies.
        $pdo->exec('grant select, insert on notes to public');
        $pdo->exec('alter table notes enable row level security');
        $pdo->exec('create policy notes_all on notes for select using (true)');
        $pdo->prepare('insert into notes (body) values (?)')->execute([$content]);

        return $project;
    }

    private function connect(PlatformProject $project): PDO
    {
        return new PDO("pgsql:host={$project->db_host};port={$project->db_port};dbname={$project->db_name}", $project->db_username, (string) $project->db_password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    /** @return list<string> */
    private function notes(PlatformProject $project): array
    {
        return $this->connect($project)->query('select body from notes order by id')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function test_a_project_is_backed_up_and_restored_without_touching_the_other_one(): void
    {
        $a = $this->project('real-a.projects.test', 'A at backup time');
        $b = $this->project('real-b.projects.test', 'B at backup time');

        (new Filesystem)->ensureDirectoryExists($this->storageRoot.'/projects/'.$a->ref.'/objects');
        file_put_contents($this->storageRoot.'/projects/'.$a->ref.'/objects/a.txt', 'file of A');

        $exit = Artisan::call('projects:backup', ['ref' => $a->ref]);
        $this->assertSame(0, $exit, Artisan::output().ProjectOperation::query()->latest('id')->value('error'));
        $archive = $this->app->make(ProjectBackups::class)->archives($a)[0]['name'];

        // After the backup: both projects change.
        $this->connect($a)->exec("insert into notes (body) values ('A after the backup')");
        $this->connect($a)->exec('create table scratch (id int)');
        $this->connect($b)->exec("insert into notes (body) values ('B after the backup')");
        file_put_contents($this->storageRoot.'/projects/'.$a->ref.'/objects/a.txt', 'changed');

        $exit = Artisan::call('projects:restore', ['ref' => $a->ref, 'archive' => $archive, '--force' => true, '--with-files' => true]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output.ProjectOperation::query()->latest('id')->value('error'));

        // A is back to the backup, under its own role, closed to the others.
        $this->assertSame(['A at backup time'], $this->notes($a));
        $this->assertSame('kept by the restore', $this->connect($a)->query("select obj_description('notes'::regclass)")->fetchColumn());
        $this->assertSame($a->db_username, $this->connect($a)->query("select tableowner from pg_tables where tablename = 'notes'")->fetchColumn());
        $this->assertFalse($this->connect($a)->query("select to_regclass('scratch') is not null")->fetchColumn());
        $this->assertFalse($this->cluster()->publicCanConnect($a->db_name));
        // Grants and policies come back with the tables: the switched roles keep working after a restore.
        $this->assertSame(['INSERT', 'SELECT'], $this->connect($a)->query("select privilege_type from information_schema.role_table_grants where table_name = 'notes' and grantee = 'PUBLIC' order by 1")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame('notes_all', $this->connect($a)->query("select policyname from pg_policies where tablename = 'notes'")->fetchColumn());
        $this->assertTrue($this->connect($a)->query("select relrowsecurity from pg_class where relname = 'notes'")->fetchColumn());
        $this->assertSame('file of A', file_get_contents($this->storageRoot.'/projects/'.$a->ref.'/objects/a.txt'));
        $this->assertSame('active', $a->refresh()->status);

        // B was never touched.
        $this->assertSame(['B at backup time', 'B after the backup'], $this->notes($b));
        $this->assertSame(0, ProjectOperation::query()->where('project_id', $b->id)->count());

        // The database that was live is kept under the retired name, with what it held.
        $retired = substr((string) ProjectOperation::query()->where('project_id', $a->id)->where('type', 'restore')->value('step'), 5);
        $this->assertStringStartsWith($a->db_name.'_o', $retired);
        $this->assertTrue($this->cluster()->databaseExists($retired));

        // The role of B cannot open the database of A, restored or retired.
        foreach ([$a->db_name, $retired] as $database) {
            try {
                new PDO("pgsql:host={$a->db_host};port={$a->db_port};dbname={$database}", $b->db_username, (string) $b->db_password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $this->fail("The role of B connected to {$database}.");
            } catch (\PDOException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }

        // In place, then dropping the previous database on a swap: nothing is left behind.
        $this->connect($a)->exec("insert into notes (body) values ('again')");
        $exit = Artisan::call('projects:restore', ['ref' => $a->ref, 'archive' => 'latest', '--in-place' => true, '--force' => true]);
        $this->assertSame(0, $exit, Artisan::output().ProjectOperation::query()->latest('id')->value('error'));
        $this->assertSame(['A at backup time'], $this->notes($a));

        $exit = Artisan::call('projects:restore', ['ref' => $a->ref, 'archive' => 'latest', '--force' => true, '--drop-previous' => true]);
        $this->assertSame(0, $exit, Artisan::output().ProjectOperation::query()->latest('id')->value('error'));
        $this->assertSame(['A at backup time'], $this->notes($a));
        $this->assertSame(['B at backup time', 'B after the backup'], $this->notes($b));
    }
}
