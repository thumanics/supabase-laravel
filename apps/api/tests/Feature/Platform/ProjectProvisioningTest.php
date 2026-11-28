<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectDomain;
use App\Models\Platform\ProjectOperation;
use App\Platform\Provisioning\OperationStepStarting;
use App\Platform\Provisioning\ProjectProvisioner;
use App\Platform\Provisioning\ProvisioningException;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class ProjectProvisioningTest extends ProvisioningTestCase
{
    public function test_a_cluster_that_refuses_the_read_only_role_does_not_fail_the_creation(): void
    {
        $this->cluster->readOnlyGrantable = false;

        $this->assertSame(0, Artisan::call('projects:create', ['ref' => self::REF, 'name' => 'New project', '--host' => 'New.Projects.Test']), Artisan::output());

        $this->assertSame('active', PlatformProject::query()->where('ref', self::REF)->firstOrFail()->status);
        $this->assertSame([], $this->cluster->readOnlyGranted);
    }

    public function test_a_creation_builds_the_role_the_database_the_migrations_and_the_domain(): void
    {
        $this->assertSame(0, Artisan::call('projects:create', ['ref' => self::REF, 'name' => 'New project', '--host' => 'New.Projects.Test']), Artisan::output());

        $project = PlatformProject::query()->where('ref', self::REF)->firstOrFail();
        $name = 'p_'.self::REF;

        $this->assertSame('active', $project->status);
        $this->assertSame($name, $project->db_name);
        $this->assertSame($name, $project->db_username);
        $this->assertSame($this->migrator->last, $project->last_migration);
        $this->assertSame([self::REF], $this->migrator->migrated);
        $this->assertSame($name, $this->cluster->databases[$name], 'the database is owned by the role of the project');
        $this->assertSame([$name], $this->cluster->secured);
        $this->assertSame([$name], $this->cluster->readOnlyGranted, 'the role of the project may switch to the read-only SQL role');
        $this->assertTrue(ProjectDomain::query()->where('host', 'new.projects.test')->where('project_id', $project->id)->where('is_primary', true)->exists());

        // A random password, the one the role got, encrypted in the registry.
        $password = (string) $project->db_password;
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $password);
        $this->assertSame($password, $this->cluster->roles[$name]);
        $stored = (string) DB::connection('platform')->table('projects')->where('ref', self::REF)->value('db_password');
        $this->assertStringNotContainsString($password, $stored);
        $this->assertStringNotContainsString($password, Artisan::output());

        $operation = ProjectOperation::query()->where('project_id', $project->id)->where('type', 'provision')->firstOrFail();
        $this->assertSame(['done', 'activate', null, 'console'], [$operation->status, $operation->step, $operation->error, $operation->requested_by]);

        // The host resolves to the new project (never requested here: entering
        // it would point the connection of the test at a database that does not exist).
        $this->assertSame('active', $this->app->make(ProjectRegistry::class)->findByHost('new.projects.test')?->status);
        $this->assertSame(0, $this->app->make(ProjectContext::class)->depth());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function steps(): array
    {
        return [
            'role' => ['role', ''],
            'database' => ['database', 'role'],
            'secure' => ['secure', 'database'],
            'migrate' => ['migrate', 'secure'],
            'seed' => ['seed', 'migrate'],
            'activate' => ['activate', 'seed'],
        ];
    }

    #[DataProvider('steps')]
    public function test_a_creation_that_fails_at_a_step_is_resumed_without_recreating_anything(string $step, string $previous): void
    {
        $operation = $this->provisioner()->request(self::REF, 'New project', 'new.projects.test');
        $password = (string) PlatformProject::query()->where('ref', self::REF)->firstOrFail()->db_password;
        $failed = false;

        Event::listen(OperationStepStarting::class, function (OperationStepStarting $event) use ($step, $password, &$failed): void {
            if ($event->step === $step && ! $failed) {
                $failed = true;

                throw new RuntimeException("connection refused for pgsql://p_x:{$password}@db:5432 password={$password}");
            }
        });

        $operation = $this->provisioner()->run($operation);
        $project = PlatformProject::query()->where('ref', self::REF)->firstOrFail();

        $this->assertSame('failed', $operation->status);
        $this->assertSame($previous, (string) $operation->step);
        $this->assertSame('failed', $project->status);
        $this->assertNotEmpty($operation->error);
        $this->assertStringNotContainsString($password, (string) $operation->error);
        $this->atHost('new.projects.test')->getJson('/up')->assertStatus(503);

        $this->assertSame(0, Artisan::call('projects:create', ['ref' => self::REF, '--resume' => true]), Artisan::output());

        $operation->refresh();
        $this->assertSame(['done', 'activate', null], [$operation->status, $operation->step, $operation->error]);
        $this->assertSame('active', $project->refresh()->status);
        $this->assertSame('active', $this->app->make(ProjectRegistry::class)->findByHost('new.projects.test')?->status, 'the cached 503 is forgotten');
        $this->assertSame(['role' => 1, 'database' => 1], $this->cluster->created);
        $this->assertSame([self::REF], $this->migrator->migrated);
        $this->assertSame($password, $this->cluster->roles['p_'.self::REF], 'the password is the one registered first');
        $this->assertSame(1, ProjectOperation::query()->where('type', 'provision')->count());

        // Done is done.
        $this->assertSame(1, Artisan::call('projects:create', ['ref' => self::REF, '--resume' => true]));
    }

    public function test_a_failure_of_the_cluster_or_of_the_migrations_keeps_no_secret_and_is_retried_by_operation(): void
    {
        $operation = $this->provisioner()->request(self::REF, 'New project', 'new.projects.test');
        $password = (string) PlatformProject::query()->where('ref', self::REF)->firstOrFail()->db_password;

        $this->cluster->failOn = 'ensureDatabase';
        $this->cluster->failWith = 'SQL: create role x password '.$password.' / '.config('database.connections.pgsql.password');
        $operation = $this->provisioner()->run($operation);
        $this->assertSame(['failed', 'role'], [$operation->status, $operation->step]);
        $this->assertStringNotContainsString($password, (string) $operation->error);
        $this->assertStringNotContainsString((string) config('database.connections.pgsql.password'), (string) $operation->error);

        // The migrator's message carries the password too.
        $this->migrator->failOnce = true;
        $this->assertSame(1, Artisan::call('projects:retry', ['operation' => (string) $operation->id]));
        $this->assertStringNotContainsString($password, Artisan::output());
        $operation->refresh();
        $this->assertSame(['failed', 'secure'], [$operation->status, $operation->step]);
        $this->assertStringNotContainsString($password, (string) $operation->error);

        $this->assertSame(0, Artisan::call('projects:retry', ['operation' => (string) $operation->id]), Artisan::output());
        $this->assertSame('active', PlatformProject::query()->where('ref', self::REF)->firstOrFail()->status);
        $this->assertSame(['role' => 1, 'database' => 1], $this->cluster->created);

        // Nothing left to run; an operation is claimed by one runner only.
        $this->assertSame(1, Artisan::call('projects:retry', ['operation' => (string) $operation->id]));
        $this->assertSame(1, Artisan::call('projects:retry', ['operation' => '999999']));
    }

    public function test_what_exists_and_is_not_in_the_registry_is_never_taken_over(): void
    {
        $name = 'p_'.self::REF;
        $refuse = function (string $reason, string $ref = self::REF, string $host = 'new.projects.test'): void {
            try {
                $this->provisioner()->request($ref, 'New project', $host);
                $this->fail("Expected {$reason}.");
            } catch (ProvisioningException $e) {
                $this->assertSame($reason, $e->reason);
            }
        };

        $this->cluster->databases[$name] = 'someone';
        $refuse('database_exists');
        $this->cluster->databases = [];

        $this->cluster->roles[$name] = 'x';
        $refuse('role_exists');
        $this->cluster->roles = [];

        $refuse('invalid_ref', 'short');
        $refuse('invalid_ref', 'p_'.str_repeat('a', 18));
        $refuse('invalid_ref', str_repeat('a', 19).'"');
        $refuse('invalid_host', self::REF, 'not a host');
        $refuse('invalid_host', self::REF, self::CONSOLE);

        $this->registerProject('a', 'a.projects.test');
        $refuse('ref_taken', str_repeat('a', 20));
        $refuse('host_taken', self::REF, 'a.projects.test');

        // The reference of the installation, even when its row left the registry.
        $installation = $this->app->make(ProjectContext::class)->base()->ref;
        PlatformProject::query()->where('ref', $installation)->delete();
        $refuse('ref_taken', $installation, 'installation-copy.projects.test');

        // A prefix that would make the name the platform database's.
        config(['projects.provisioning.name_prefix' => 'drop table; ']);
        $refuse('invalid_prefix');
        config(['projects.provisioning.name_prefix' => 'p_']);

        $this->assertSame(0, PlatformProject::query()->where('ref', self::REF)->count());
        $this->assertSame(['role' => 0, 'database' => 0], $this->cluster->created);

        // A registry row that does not point at the derived names is not ours either.
        $operation = $this->provisioner()->request(self::REF, 'New project', 'new.projects.test');
        PlatformProject::query()->where('ref', self::REF)->update(['db_name' => (string) config('database.connections.pgsql.database')]);
        $operation = $this->provisioner()->run($operation);
        $this->assertSame('failed', $operation->status);
        $this->assertSame(['role' => 0, 'database' => 0], $this->cluster->created);
    }

    public function test_no_project_is_created_while_a_database_of_the_registry_is_open_to_every_role(): void
    {
        // The role of a project is a member of the cluster roles that hold
        // table rights everywhere: an open database would be readable by it.
        $installation = PlatformProject::query()->orderBy('id')->firstOrFail();
        $this->cluster->open = [$installation->db_name];

        $this->assertSame(1, Artisan::call('projects:create', ['ref' => self::REF, 'name' => 'x', '--host' => 'new.projects.test']));
        $this->assertStringContainsString('REVOKE CONNECT', Artisan::output());
        $this->api('POST', '/projects', ['ref' => self::REF, 'name' => 'x', 'host' => 'new.projects.test'])
            ->assertStatus(409)->assertJsonPath('error', 'cluster_open');

        $this->assertSame(0, PlatformProject::query()->where('ref', self::REF)->count());
        $this->assertSame(['role' => 0, 'database' => 0], $this->cluster->created);

        $this->cluster->open = [];
        $this->assertSame(0, Artisan::call('projects:create', ['ref' => self::REF, 'name' => 'x', '--host' => 'new.projects.test']), Artisan::output());
    }

    public function test_the_commands_refuse_single_mode_and_an_incapable_role(): void
    {
        $this->cluster->capable = false;
        $this->assertSame(1, Artisan::call('projects:create', ['ref' => self::REF, 'name' => 'x', '--host' => 'new.projects.test']));
        $this->cluster->capable = true;

        config(['projects.mode' => 'single']);

        foreach ([
            ['projects:create', ['ref' => self::REF, 'name' => 'x', '--host' => 'new.projects.test']],
            ['projects:migrate', ['--all' => true]],
            ['projects:suspend', ['ref' => self::REF]],
            ['projects:resume', ['ref' => self::REF]],
            ['projects:delete', ['ref' => self::REF]],
            ['projects:purge', []],
            ['projects:retry', ['operation' => '1']],
        ] as [$command, $arguments]) {
            $this->assertSame(1, Artisan::call($command, $arguments), $command);
        }

        $this->assertSame(0, PlatformProject::query()->where('ref', self::REF)->count());
        $this->assertSame(['role' => 0, 'database' => 0], $this->cluster->created);
    }

    public function test_migrations_run_project_by_project_and_a_failing_project_does_not_stop_the_others(): void
    {
        $a = $this->registerProject('a', 'a.projects.test');
        $b = $this->registerProject('b', 'b.projects.test', status: 'suspended');
        $c = $this->registerProject('c', 'c.projects.test', status: 'deleting');
        $installation = PlatformProject::query()->orderBy('id')->firstOrFail();

        $this->migrator->failFor = [$a->ref];

        $this->assertSame(1, Artisan::call('projects:migrate', ['--all' => true]));
        $output = Artisan::output();

        $this->assertStringContainsString($a->ref, $output);
        $this->assertSame([$installation->ref, $b->ref], $this->migrator->migrated, 'serial, in order, the deleted project skipped');
        $this->assertNull($a->refresh()->last_migration);
        $this->assertSame('active', $a->status, 'a failed migration is reported, the project keeps its status');
        $this->assertSame($this->migrator->last, $b->refresh()->last_migration);
        $this->assertNull($c->refresh()->last_migration);

        $failed = ProjectOperation::query()->where('project_id', $a->id)->where('type', 'migrate')->firstOrFail();
        $this->assertSame('failed', $failed->status);
        $this->assertStringNotContainsString((string) $a->db_password ?: 'no-password', (string) $failed->error);
        $this->assertSame('done', ProjectOperation::query()->where('project_id', $b->id)->where('type', 'migrate')->firstOrFail()->status);

        // One project, once it is fixed.
        $this->migrator->failFor = [];
        $this->assertSame(0, Artisan::call('projects:migrate', ['ref' => $a->ref]));
        $this->assertSame($this->migrator->last, $a->refresh()->last_migration);
        $this->assertSame(1, Artisan::call('projects:migrate', ['ref' => $c->ref]));
        $this->assertSame(1, Artisan::call('projects:migrate'));
    }

    public function test_suspend_and_resume_from_the_console(): void
    {
        $this->registerProject('a', 'a.projects.test');
        $ref = str_repeat('a', 20);
        $this->atHost('a.projects.test')->get('/up')->assertOk();

        $this->assertSame(0, Artisan::call('projects:suspend', ['ref' => $ref, '--reason' => 'Unpaid']));
        $this->atHost('a.projects.test')->getJson('/up')->assertStatus(503)->assertJsonPath('code', 'project_suspended');
        $this->assertSame('Unpaid', PlatformProject::query()->where('ref', $ref)->firstOrFail()->suspension_reason);
        $this->assertSame(1, Artisan::call('projects:suspend', ['ref' => $ref]));

        $this->assertSame(0, Artisan::call('projects:resume', ['ref' => $ref]));
        $this->atHost('a.projects.test')->get('/up')->assertOk();
        $this->assertSame(1, Artisan::call('projects:resume', ['ref' => $ref]));
        $this->assertSame(1, Artisan::call('projects:resume', ['ref' => str_repeat('z', 20)]));

        $this->assertSame(['suspend', 'resume'], ProjectOperation::query()->where('requested_by', 'console')->orderBy('id')->pluck('type')->all());
    }

    public function test_a_deletion_is_deferred_then_purged_once_the_retention_is_over(): void
    {
        $project = $this->created();
        $name = 'p_'.self::REF;
        $directory = $this->storageRoot.DIRECTORY_SEPARATOR.'projects'.DIRECTORY_SEPARATOR.self::REF;
        File::ensureDirectoryExists($directory.'/private');
        File::put($directory.'/private/file.txt', 'x');
        File::put($this->storageRoot.'/keep.txt', 'x');
        $this->assertSame('active', $this->app->make(ProjectRegistry::class)->findByHost('new.projects.test')?->status);

        $this->assertSame(0, Artisan::call('projects:delete', ['ref' => self::REF]));

        $project->refresh();
        $this->assertSame('deleting', $project->status);
        $this->assertNotNull($project->purge_after);
        $this->assertSame(1, PlatformProject::query()->where('ref', self::REF)
            ->where('purge_after', '>', now()->addDays(30)->subMinute())->where('purge_after', '<=', now()->addDays(30))->count(), 'purge in 30 days');
        $this->atHost('new.projects.test')->getJson('/up')->assertNotFound();
        $this->assertSame(1, Artisan::call('projects:delete', ['ref' => self::REF]), 'already deleted');

        // The data stays during the retention.
        $this->assertSame(0, Artisan::call('projects:purge'));
        $this->assertArrayHasKey($name, $this->cluster->databases);
        $this->assertFileExists($directory.'/private/file.txt');

        $this->travel(31)->days();

        // A purge that fails half way is resumed by the next run.
        $this->cluster->failOn = 'dropRole';
        $this->assertSame(1, Artisan::call('projects:purge'));
        $this->assertSame('deleting', $project->refresh()->status);
        $this->assertArrayNotHasKey($name, $this->cluster->databases);
        $this->assertArrayHasKey($name, $this->cluster->roles);

        $this->assertSame(0, Artisan::call('projects:purge'));
        $project->refresh();
        $this->assertSame('deleted', $project->status);
        $this->assertNull($project->db_password);
        $this->assertSame(['role' => 1, 'database' => 1], $this->cluster->dropped);
        $this->assertDirectoryDoesNotExist($directory);
        $this->assertFileExists($this->storageRoot.'/keep.txt');
        $this->assertSame(0, ProjectDomain::query()->where('project_id', $project->id)->count());
        $this->assertSame(1, ProjectOperation::query()->where('type', 'purge')->count());
        $this->assertSame('done', ProjectOperation::query()->where('type', 'purge')->firstOrFail()->status);

        // Nothing left; the reference is not reused.
        $this->assertSame(0, Artisan::call('projects:purge'));
        $this->expectException(ProvisioningException::class);
        $this->provisioner()->request(self::REF, 'Again', 'again.projects.test');
    }

    public function test_a_migration_is_refused_while_another_or_the_creation_waits_or_runs(): void
    {
        $project = $this->created();
        $pending = $this->provisioner()->requestMigration($project, 'console');

        foreach (['pending', 'running'] as $status) {
            $pending->forceFill(['status' => $status])->save();

            try {
                $this->provisioner()->requestMigration($project, 'console');
                $this->fail("A second migration was accepted while one is {$status}.");
            } catch (ProvisioningException $e) {
                $this->assertSame('operation_in_progress', $e->reason);
            }

            $this->api('POST', '/projects/'.self::REF.'/migrate')->assertStatus(409)->assertJsonPath('error', 'operation_in_progress');
        }

        $this->assertSame(1, ProjectOperation::query()->where('type', 'migrate')->count());
        $this->assertSame([self::REF], $this->migrator->migrated, 'nothing more than the creation ran');

        // Once it is over (done or failed), the next one is accepted.
        $pending->forceFill(['status' => 'pending'])->save();
        $this->assertSame('done', $this->provisioner()->run($pending)->status);
        $this->api('POST', '/projects/'.self::REF.'/migrate')->assertStatus(202);
        $this->assertSame(2, ProjectOperation::query()->where('type', 'migrate')->where('status', 'done')->count());

        // A creation that waits blocks it too.
        ProjectOperation::query()->where('type', 'provision')->update(['status' => 'pending']);
        $this->api('POST', '/projects/'.self::REF.'/migrate')->assertStatus(409)->assertJsonPath('error', 'operation_in_progress');
    }

    public function test_one_operation_runs_at_a_time_on_a_project(): void
    {
        $project = $this->created();
        $other = $this->created('q3x9a7q2m5z8w1c4v6b1', 'other.projects.test');
        $operation = $this->provisioner()->requestMigration($project, 'console');
        $otherOperation = $this->provisioner()->requestMigration($other, 'console');

        // Another process (a second session on the same database) is running an operation on the project.
        config(['database.connections.lock_holder' => config('database.connections.'.config('database.default'))]);

        try {
            DB::connection('lock_holder')->selectOne('select pg_advisory_lock(?, ?)', [ProjectProvisioner::LOCK_NAMESPACE, $project->id]);

            try {
                $this->provisioner()->run($operation);
                $this->fail('The operation ran while another holds the project.');
            } catch (ProvisioningException $e) {
                $this->assertSame('operation_in_progress', $e->reason);
            }

            $this->assertSame(['pending', null], [$operation->refresh()->status, $operation->started_at], 'left untouched for a later run');
            $this->assertSame([self::REF, $other->ref], $this->migrator->migrated);

            // Per project: the other one is not held.
            $this->assertSame('done', $this->provisioner()->run($otherOperation)->status);
        } finally {
            DB::purge('lock_holder');
        }

        // The other process is gone: the operation runs, and gives the lock back.
        $this->assertSame('done', $this->provisioner()->run($operation)->status);
        $this->assertSame('done', $this->provisioner()->run($this->provisioner()->requestMigration($project, 'console'))->status);
    }

    public function test_a_project_deleted_while_it_is_created_is_never_made_active_or_failed(): void
    {
        $deleted = function (): void {
            PlatformProject::query()->where('ref', self::REF)->update(['status' => 'deleting', 'purge_after' => now()->addDays(30)]);
        };

        // Deleted just before the last step: the activation finds it gone.
        $operation = $this->provisioner()->request(self::REF, 'New project', 'new.projects.test');
        Event::listen(OperationStepStarting::class, function (OperationStepStarting $event) use ($deleted): void {
            if ($event->step === 'activate') {
                $deleted();
            }
        });

        $operation = $this->provisioner()->run($operation);
        $project = PlatformProject::query()->where('ref', self::REF)->firstOrFail();

        $this->assertSame(['failed', 'seed'], [$operation->status, $operation->step]);
        $this->assertStringContainsString('deleting', (string) $operation->error);
        $this->assertSame('deleting', $project->status, 'neither active nor failed');
        $this->atHost('new.projects.test')->getJson('/up')->assertNotFound();

        // A step that fails after the deletion does not bring it back as `failed` either,
        // and a deleted project is not provisioned again.
        $again = $this->provisioner()->run($operation);
        $this->assertSame('failed', $again->status);
        $this->assertSame('deleting', $project->refresh()->status);
        $this->assertSame([self::REF], $this->migrator->migrated);
    }

    public function test_a_project_with_an_operation_waiting_or_running_is_not_deleted(): void
    {
        $project = $this->created();
        $operation = $this->provisioner()->requestMigration($project, 'console');

        foreach (['pending', 'running'] as $status) {
            $operation->forceFill(['status' => $status])->save();

            $this->assertSame(1, Artisan::call('projects:delete', ['ref' => self::REF]));
            $this->api('DELETE', '/projects/'.self::REF)->assertStatus(409)->assertJsonPath('error', 'operation_in_progress');
            $this->assertSame(['active', null], [$project->refresh()->status, $project->purge_after]);
        }

        $this->assertSame(0, ProjectOperation::query()->where('type', 'delete')->count());

        $operation->forceFill(['status' => 'failed'])->save();
        $this->api('DELETE', '/projects/'.self::REF)->assertStatus(202)->assertJsonPath('data.status', 'deleting');
        $this->assertSame('deleting', $project->refresh()->status);
        $this->assertSame(1, ProjectOperation::query()->where('type', 'delete')->where('status', 'done')->count());
    }

    public function test_provisioning_never_uses_the_role_of_the_installation(): void
    {
        // The administration connection no longer falls back on DB_USERNAME / DB_PASSWORD.
        if (! env('PLATFORM_ADMIN_DB_USERNAME') && ! env('PLATFORM_DB_USERNAME')) {
            $connection = (require config_path('database.php'))['connections']['platform_admin'];
            $this->assertNull($connection['username']);
        }

        if (! env('PLATFORM_ADMIN_DB_PASSWORD') && ! env('PLATFORM_DB_PASSWORD')) {
            $connection = (require config_path('database.php'))['connections']['platform_admin'];
            $this->assertSame('', $connection['password']);
        }

        $installation = $this->app->make(ProjectContext::class)->base()->dbUsername;
        $this->assertNotSame('', $installation);

        foreach ([$installation, '', null] as $role) {
            config(['database.connections.platform_admin.username' => $role]);

            try {
                $this->provisioner()->request(self::REF, 'New project', 'new.projects.test');
                $this->fail('A project was registered with the role of the installation as administration role.');
            } catch (ProvisioningException $e) {
                $this->assertSame('admin_role_forbidden', $e->reason);
            }

            // Refused before the role is used at all, were it only to read its rights.
            $this->cluster->capable = false;

            foreach ([['name' => 'New project', '--host' => 'new.projects.test'], ['--resume' => true]] as $arguments) {
                $this->assertSame(1, Artisan::call('projects:create', ['ref' => self::REF] + $arguments));
                $output = Artisan::output();
                $this->assertStringContainsString('PLATFORM_ADMIN_DB_USERNAME', $output);
                $this->assertStringNotContainsString('CREATEDB', $output);
            }

            $this->cluster->capable = true;
            $this->api('POST', '/projects', ['ref' => self::REF, 'name' => 'New project', 'host' => 'new.projects.test'])
                ->assertStatus(409)->assertJsonPath('error', 'admin_role_forbidden');
        }

        $this->assertSame(0, PlatformProject::query()->where('ref', self::REF)->count());
        $this->assertSame(['role' => 0, 'database' => 0], $this->cluster->created);

        // A creation registered before is not resumed with that role either.
        config(['database.connections.platform_admin.username' => 'platform_admin_of_the_tests']);
        $operation = $this->provisioner()->request(self::REF, 'New project', 'new.projects.test');
        config(['database.connections.platform_admin.username' => $installation]);

        $operation = $this->provisioner()->run($operation);
        $this->assertSame('failed', $operation->status);
        $this->assertStringContainsString('PLATFORM_ADMIN_DB_USERNAME', (string) $operation->error);
        $this->assertSame(['role' => 0, 'database' => 0], $this->cluster->created);
    }

    public function test_the_installation_and_a_project_not_provisioned_here_are_never_deleted_or_purged(): void
    {
        $installation = PlatformProject::query()->orderBy('id')->firstOrFail();
        $this->cluster->databases[$installation->db_name] = $installation->db_username;

        $this->assertFalse($this->app->make(ProjectProvisioner::class)->ownsTarget($installation));
        $this->assertSame(1, Artisan::call('projects:delete', ['ref' => $installation->ref]));
        $this->assertSame('active', $installation->refresh()->status);

        // Even with a registry row forced to `deleting`, the purge leaves it alone.
        $installation->forceFill(['status' => 'deleting', 'purge_after' => now()->subDay()])->save();
        $this->assertSame(1, Artisan::call('projects:purge'));
        $this->assertSame('deleting', $installation->refresh()->status);
        $this->assertSame(['role' => 0, 'database' => 0], $this->cluster->dropped);
        $this->assertArrayHasKey($installation->db_name, $this->cluster->databases);
    }
}
