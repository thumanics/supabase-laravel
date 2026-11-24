<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Jobs\Platform\RunProjectBackup;
use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;
use App\Platform\Backup\DatabaseDumper;
use App\Platform\Backup\ProjectBackups;
use App\Platform\Provisioning\ProvisioningException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Platform\Support\FakeDatabaseDumper;
use ZipArchive;

/**
 * Step 11: backup and targeted restore of a project, with a cluster and a
 * dumper in memory (no pg_dump needed, no database created). The real tools
 * are exercised by ProjectBackupRealTest when they are installed.
 */
class ProjectBackupTest extends ProvisioningTestCase
{
    private const OTHER = 'b7b7b7b7b7b7b7b7b7b7';

    private FakeDatabaseDumper $dumper;

    private PlatformProject $a;

    private PlatformProject $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dumper = new FakeDatabaseDumper;
        $this->app->instance(DatabaseDumper::class, $this->dumper);

        $this->a = $this->created();
        $this->b = $this->created(self::OTHER, 'other.projects.test');
        $this->dumper->contents = [$this->a->db_name => 'data of A', $this->b->db_name => 'data of B'];
    }

    private function backups(): ProjectBackups
    {
        return $this->app->make(ProjectBackups::class);
    }

    private function filesOf(PlatformProject $project): string
    {
        return $this->storageRoot.'/projects/'.$project->ref;
    }

    private function backup(PlatformProject $project): string
    {
        $this->travel(1)->seconds();
        $exit = Artisan::call('projects:backup', ['ref' => $project->ref]);
        $this->assertSame(0, $exit, Artisan::output());

        return $this->backups()->archives($project)[0]['name'];
    }

    public function test_a_backup_is_an_encrypted_archive_of_the_database_and_the_files_of_that_project_only(): void
    {
        $files = new Filesystem;
        $files->ensureDirectoryExists($this->filesOf($this->a).'/objects');
        $files->put($this->filesOf($this->a).'/objects/report.txt', 'file of A');
        $files->ensureDirectoryExists($this->filesOf($this->b).'/objects');
        $files->put($this->filesOf($this->b).'/objects/secret.txt', 'file of B');

        $first = $this->backup($this->a);
        $second = $this->backup($this->a);
        $path = $this->backups()->directory($this->a).DIRECTORY_SEPARATOR.$second;

        $this->assertStringContainsString(DIRECTORY_SEPARATOR.'projects'.DIRECTORY_SEPARATOR.$this->a->ref.DIRECTORY_SEPARATOR.'backups', $path);
        $this->assertSame(['dump', $this->a->db_name, $this->a->db_username, false], $this->dumper->calls[0], 'dumped with the credentials of the project');
        $this->assertNotContains($this->b->db_name, array_column($this->dumper->calls, 1));

        $raw = (string) file_get_contents($path);
        $this->assertStringNotContainsString('data of A', $raw);
        $this->assertStringNotContainsString('file of A', $raw);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        sort($names);
        // The second archive holds neither the first one nor anything of project B.
        $this->assertSame(['database.dump', 'files/objects/report.txt', 'manifest.json'], $names);
        $this->assertFalse($zip->getFromName('database.dump'), 'unreadable without the key');
        $zip->setPassword(hash_hmac('sha256', 'project-backup|'.$this->a->ref, (string) config('app.key')));
        $this->assertSame('DUMP:data of A', $zip->getFromName('database.dump'));
        $zip->setPassword(hash_hmac('sha256', 'project-backup|'.$this->b->ref, (string) config('app.key')));
        $this->assertFalse($zip->getFromName('database.dump'), 'the key of another project does not open it');
        $zip->close();

        $operation = ProjectOperation::query()->where('project_id', $this->a->id)->where('type', 'backup')->latest('id')->firstOrFail();
        $this->assertSame('done', $operation->status);
        $this->assertSame($second, $operation->step);
        $this->assertSame('cli', $operation->requested_by);
        $this->assertNotSame($first, $second);
        $this->assertSame([], $this->backups()->archives($this->b));
    }

    public function test_the_retention_keeps_the_newest_archives(): void
    {
        config(['projects.backup.keep' => 2]);

        $first = $this->backup($this->a);
        $this->backup($this->a);
        $third = $this->backup($this->a);

        $names = array_column($this->backups()->archives($this->a), 'name');
        $this->assertCount(2, $names);
        $this->assertSame($third, $names[0]);
        $this->assertNotContains($first, $names);
    }

    public function test_backup_all_covers_the_active_and_suspended_projects(): void
    {
        $this->a->forceFill(['status' => 'suspended'])->save();
        config(['projects.backup.key' => 'another-key']);

        $exit = Artisan::call('projects:backup', ['--all' => true, '--only-db' => true]);
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertCount(1, $this->backups()->archives($this->a), 'a suspended project is backed up too');
        $this->assertCount(1, $this->backups()->archives($this->b));

        $this->assertSame(1, Artisan::call('projects:backup'));
        config(['projects.mode' => 'single']);
        $this->assertSame(1, Artisan::call('projects:backup', ['--all' => true]));
    }

    public function test_a_restore_goes_to_a_new_database_then_swaps_without_touching_another_project(): void
    {
        $archive = $this->backup($this->a);
        $this->dumper->contents[$this->a->db_name] = 'A after the incident';
        $this->dumper->contents[$this->b->db_name] = 'B changed since';
        $roles = $this->cluster->roles;

        $exit = Artisan::call('projects:restore', ['ref' => $this->a->ref, 'archive' => $archive, '--force' => true]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);

        [$live, $temporary, $retired] = $this->cluster->swapped[0];
        $this->assertSame($this->a->db_name, $live);
        $this->assertStringStartsWith($this->a->db_name.'_r', $temporary);
        $this->assertStringStartsWith($this->a->db_name.'_o', $retired);
        $this->assertStringContainsString($retired, $output);

        // Restored with the role of the project, into the new database only.
        $restore = array_values(array_filter($this->dumper->calls, static fn (array $call): bool => $call[0] === 'restore'));
        $this->assertSame([['restore', $temporary, $this->a->db_username, false]], $restore);
        $this->assertSame('data of A', $this->dumper->contents[$temporary]);
        $this->assertContains($temporary, $this->cluster->secured, 'the new database is closed to the other roles before it holds data');

        // Project B: database, role, registry row and files untouched.
        $this->assertSame('B changed since', $this->dumper->contents[$this->b->db_name]);
        $this->assertSame($this->b->db_username, $this->cluster->databases[$this->b->db_name]);
        $this->assertSame($roles, $this->cluster->roles);
        $this->assertSame('active', $this->b->refresh()->status);
        $this->assertSame(0, ProjectOperation::query()->where('project_id', $this->b->id)->where('type', 'restore')->count());

        $this->assertSame('active', $this->a->refresh()->status, 'served again after the swap');
        $this->assertNull($this->a->suspension_reason);
        $operation = ProjectOperation::query()->where('project_id', $this->a->id)->where('type', 'restore')->firstOrFail();
        $this->assertSame('done', $operation->status);
        $this->assertSame('swap:'.$retired, $operation->step);

        // --drop-previous removes the database that was live.
        $this->assertSame(0, Artisan::call('projects:restore', ['ref' => $this->a->ref, 'archive' => 'latest', '--force' => true, '--drop-previous' => true]));
        $this->assertArrayNotHasKey($this->cluster->swapped[1][2], $this->cluster->databases);
    }

    public function test_a_failed_restore_leaves_the_project_as_it_was(): void
    {
        $archive = $this->backup($this->a);
        $databases = $this->cluster->databases;
        $this->dumper->failRestore = true;

        $this->assertSame(1, Artisan::call('projects:restore', ['ref' => $this->a->ref, 'archive' => $archive, '--force' => true]));

        $operation = ProjectOperation::query()->where('project_id', $this->a->id)->where('type', 'restore')->firstOrFail();
        $this->assertSame('failed', $operation->status);
        $this->assertStringNotContainsString((string) $this->a->db_password, (string) $operation->error);
        $this->assertSame($databases, $this->cluster->databases, 'the temporary database is dropped');
        $this->assertSame([], $this->cluster->swapped);
        $this->assertSame('active', $this->a->refresh()->status);

        // A swap that fails gives the project back, active, on the database it had.
        $this->dumper->failRestore = false;
        $this->cluster->failOn = 'swapDatabases';
        $this->assertSame(1, Artisan::call('projects:restore', ['ref' => $this->a->ref, 'archive' => $archive, '--force' => true]));
        $this->assertSame($databases, $this->cluster->databases);
        $this->assertSame('active', $this->a->refresh()->status);
    }

    public function test_an_archive_of_another_project_or_a_strange_name_is_refused(): void
    {
        $archive = $this->backup($this->a);
        $calls = count($this->dumper->calls);

        foreach ([$archive, '../'.$this->a->ref.'/backups/'.$archive, 'nothing.zip'] as $name) {
            $this->assertSame(1, Artisan::call('projects:restore', ['ref' => $this->b->ref, 'archive' => $name, '--force' => true]));
        }

        // Even copied under the name of B, the archive of A does not open with the key of B.
        $copy = preg_replace('/'.$this->a->ref.'/', $this->b->ref, $archive);
        (new Filesystem)->ensureDirectoryExists($this->backups()->directory($this->b));
        copy($this->backups()->directory($this->a).'/'.$archive, $this->backups()->directory($this->b).'/'.$copy);
        $this->assertSame(1, Artisan::call('projects:restore', ['ref' => $this->b->ref, 'archive' => $copy, '--force' => true]));

        $this->assertCount($calls, $this->dumper->calls, 'nothing was restored');
        $this->assertSame([], $this->cluster->swapped);
        $this->assertSame('data of B', $this->dumper->contents[$this->b->db_name]);
    }

    public function test_in_place_and_files_are_on_request_and_the_installation_is_never_swapped(): void
    {
        $files = new Filesystem;
        $files->ensureDirectoryExists($this->filesOf($this->a).'/objects');
        $files->put($this->filesOf($this->a).'/objects/report.txt', 'before');
        $archive = $this->backup($this->a);
        $files->put($this->filesOf($this->a).'/objects/report.txt', 'after');
        $this->dumper->contents[$this->a->db_name] = 'changed';

        // Without --force the question is asked, and "no" restores nothing.
        $this->artisan('projects:restore', ['ref' => $this->a->ref, 'archive' => $archive, '--in-place' => true])
            ->expectsConfirmation("Restore project {$this->a->ref} IN PLACE? Its current data is replaced by the archive.", 'no')
            ->assertExitCode(1);
        $this->assertSame('changed', $this->dumper->contents[$this->a->db_name]);

        $this->assertSame(0, Artisan::call('projects:restore', ['ref' => $this->a->ref, 'archive' => $archive, '--in-place' => true, '--with-files' => true, '--force' => true]));
        $this->assertSame('data of A', $this->dumper->contents[$this->a->db_name]);
        $this->assertSame(['restore', $this->a->db_name, $this->a->db_username, true], end($this->dumper->calls));
        $this->assertSame('before', $files->get($this->filesOf($this->a).'/objects/report.txt'));
        $this->assertSame([], $this->cluster->swapped);

        // The installation (project 1) is backed up, but never swapped.
        $installation = PlatformProject::query()->orderBy('id')->firstOrFail();
        $this->assertSame(0, Artisan::call('projects:backup', ['ref' => $installation->ref, '--only-db' => true]));
        $this->assertSame(1, Artisan::call('projects:restore', ['ref' => $installation->ref, 'archive' => 'latest', '--force' => true]));
        $this->assertStringContainsString('in-place', Artisan::output());
        $this->assertSame([], $this->cluster->swapped);
    }

    public function test_the_tick_backs_every_project_up_at_the_configured_time(): void
    {
        config(['projects.backup.at' => '02:30', 'projects.usage.at' => '']);
        Process::fake(fn () => Process::result());

        $this->travelTo(now()->setTime(2, 29));
        $this->assertSame(0, Artisan::call('projects:schedule-run'), Artisan::output());
        $this->assertSame([], $this->backups()->archives($this->a));

        $this->travelTo(now()->setTime(2, 30));
        $this->assertSame(0, Artisan::call('projects:schedule-run'), Artisan::output());
        $this->assertCount(1, $this->backups()->archives($this->a));
        $this->assertCount(1, $this->backups()->archives($this->b));
    }

    public function test_an_in_place_restore_suspends_the_project_while_it_runs(): void
    {
        $archive = $this->backup($this->a);
        $seen = null;
        $this->dumper->duringRestore = function () use (&$seen): void {
            $seen = PlatformProject::query()->whereKey($this->a->id)->value('status');
        };

        $this->assertSame(0, Artisan::call('projects:restore', ['ref' => $this->a->ref, 'archive' => $archive, '--in-place' => true, '--force' => true]));
        $this->assertSame('suspended', $seen);
        $this->assertSame('active', $this->a->refresh()->status);

        // A project suspended by an administrator stays suspended.
        $this->b->forceFill(['status' => 'suspended', 'suspension_reason' => 'unpaid'])->save();
        $archive = $this->backup($this->b);
        $this->assertSame(0, Artisan::call('projects:restore', ['ref' => $this->b->ref, 'archive' => $archive, '--in-place' => true, '--force' => true]));
        $this->assertSame('suspended', $this->b->refresh()->status);
        $this->assertSame('unpaid', $this->b->suspension_reason);
    }

    public function test_the_console_api_lists_the_archives_and_queues_a_backup(): void
    {
        Queue::fake();
        $archive = $this->backup($this->a);

        $this->api('GET', "/projects/{$this->a->ref}/backups")->assertOk()->assertJsonPath('data.0.name', $archive);
        $this->api('GET', "/projects/{$this->b->ref}/backups")->assertOk()->assertExactJson(['data' => []]);
        $this->api('POST', "/projects/{$this->a->ref}/backups")->assertStatus(202);
        Queue::assertPushed(RunProjectBackup::class, fn ($job): bool => $job->projectId === $this->a->id);
    }

    public function test_a_purge_drops_what_the_restores_left_then_the_role(): void
    {
        $archive = $this->backup($this->a);
        $this->assertSame(0, Artisan::call('projects:restore', ['ref' => $this->a->ref, 'archive' => $archive, '--force' => true]));

        $retired = $this->cluster->swapped[0][2];
        $orphan = $this->a->db_name.'_r0a1b2c3d';
        $this->cluster->databases[$orphan] = $this->a->db_username;
        $this->assertSame($this->a->db_username, $this->cluster->databases[$retired]);

        // What a restore left is a database of the cluster like the others: closed, or no new project.
        $this->cluster->open = [$retired];

        try {
            $this->provisioner()->request('c9c9c9c9c9c9c9c9c9c9', 'C', 'c.projects.test');
            $this->fail('A project was created while a retired database is open to every role.');
        } catch (ProvisioningException $e) {
            $this->assertSame('cluster_open', $e->reason);
        }

        $this->cluster->open = [];
        $this->assertSame(0, Artisan::call('projects:delete', ['ref' => $this->a->ref]));
        $this->travel(31)->days();
        $this->assertSame(0, Artisan::call('projects:purge'), Artisan::output());

        $this->assertSame('deleted', $this->a->refresh()->status);
        $this->assertArrayNotHasKey($this->a->db_username, $this->cluster->roles);
        $this->assertNotContains($this->a->db_username, $this->cluster->databases, 'nothing of the project is left in the cluster');
        $this->assertArrayNotHasKey($retired, $this->cluster->databases);
        $this->assertArrayNotHasKey($orphan, $this->cluster->databases);
        $this->assertSame($this->b->db_username, $this->cluster->databases[$this->b->db_name]);
    }

    public function test_an_archive_with_an_entry_that_is_not_encrypted_is_refused(): void
    {
        $archive = $this->backup($this->a);
        $calls = count($this->dumper->calls);

        // Somebody without the key can still add a clear entry to the file.
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->backups()->directory($this->a).'/'.$archive));
        $zip->addFromString('files/objects/planted.txt', 'planted');
        $this->assertTrue($zip->close());

        $this->assertSame(1, Artisan::call('projects:restore', ['ref' => $this->a->ref, 'archive' => $archive, '--in-place' => true, '--with-files' => true, '--force' => true]));
        $this->assertStringContainsString('not encrypted', Artisan::output());
        $this->assertCount($calls, $this->dumper->calls, 'nothing was restored');
        $this->assertFileDoesNotExist($this->filesOf($this->a).'/objects/planted.txt');

        $operation = ProjectOperation::query()->where('project_id', $this->a->id)->where('type', 'restore')->firstOrFail();
        $this->assertSame('failed', $operation->status);
    }

    public function test_a_restore_of_the_installation_never_writes_into_the_files_of_a_project(): void
    {
        $installation = PlatformProject::query()->orderBy('id')->firstOrFail();
        $installation->forceFill(['storage_root' => $this->storageRoot])->save();
        $this->assertSame(0, Artisan::call('projects:backup', ['ref' => $installation->ref, '--only-db' => true]));
        $archive = $this->backups()->archives($installation)[0]['name'];
        $calls = count($this->dumper->calls);

        // Even encrypted with the right key: `projects/` is not part of the files of the installation.
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->backups()->directory($installation).'/'.$archive));
        $zip->setPassword(hash_hmac('sha256', 'project-backup|'.$installation->ref, (string) config('app.key')));
        $entry = 'files/projects/'.$this->a->ref.'/objects/planted.txt';
        $zip->addFromString($entry, 'planted');
        $zip->setEncryptionName($entry, ZipArchive::EM_AES_256);
        $this->assertTrue($zip->close());

        $this->assertSame(1, Artisan::call('projects:restore', ['ref' => $installation->ref, 'archive' => $archive, '--in-place' => true, '--with-files' => true, '--force' => true]));
        $this->assertStringContainsString('outside the files of this project', Artisan::output());
        $this->assertCount($calls, $this->dumper->calls, 'refused before the database is touched');
        $this->assertFileDoesNotExist($this->filesOf($this->a).'/objects/planted.txt');

        // Without the files, the same archive restores the database.
        $this->assertSame(0, Artisan::call('projects:restore', ['ref' => $installation->ref, 'archive' => $archive, '--in-place' => true, '--force' => true]));
    }

    public function test_the_queued_backup_outlives_the_dump_and_no_dump_is_left_behind(): void
    {
        config(['projects.backup.timeout' => 120]);
        $this->assertGreaterThan(120, (new RunProjectBackup($this->a->id))->timeout);

        $before = glob(rtrim(sys_get_temp_dir(), '/\\').'/project-backup-*') ?: [];
        $archive = $this->backup($this->a);
        $this->dumper->failRestore = true;
        $this->assertSame(1, Artisan::call('projects:restore', ['ref' => $this->a->ref, 'archive' => $archive, '--in-place' => true, '--force' => true]));

        $this->assertSame($before, glob(rtrim(sys_get_temp_dir(), '/\\').'/project-backup-*') ?: [], 'no temporary dump outlives a run, failed or not');
    }
}
