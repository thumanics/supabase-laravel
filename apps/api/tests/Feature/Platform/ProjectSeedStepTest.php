<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;
use App\Models\User;
use App\Platform\Provisioning\OperationStepStarting;
use App\Platform\Provisioning\ProjectProvisioner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The `seed` step of the state machine, with a cluster, a migrator and a
 * seeder in memory: where it runs, how it is resumed, and when a migration
 * brings the reference data to a project that has none. What the real seeder
 * writes is in ProjectAdministratorTest and ProjectFirstAdminRealTest.
 */
class ProjectSeedStepTest extends ProvisioningTestCase
{
    public function test_a_new_project_is_seeded_after_its_migrations_and_before_it_is_active(): void
    {
        $steps = [];
        $statusAtSeed = null;
        Event::listen(OperationStepStarting::class, function (OperationStepStarting $event) use (&$steps, &$statusAtSeed): void {
            $steps[] = $event->step;

            if ($event->step === 'seed') {
                $statusAtSeed = PlatformProject::query()->where('ref', self::REF)->value('status');
            }
        });

        $project = $this->created();

        $this->assertSame(['role', 'database', 'secure', 'migrate', 'seed', 'activate'], $steps);
        $this->assertSame(ProjectProvisioner::STEPS[ProjectProvisioner::TYPE_PROVISION], $steps);
        $this->assertSame('provisioning', $statusAtSeed, 'nobody is served by a project that has no role yet');
        $this->assertSame([[self::REF, false]], $this->projectSeeder->calls, 'a creation always seeds');
        $this->assertSame('active', $project->status);
    }

    public function test_a_creation_whose_seeding_fails_is_resumed_at_the_seeding_without_migrating_again(): void
    {
        $this->projectSeeder->failOnce = true;

        $operation = $this->provisioner()->run($this->provisioner()->request(self::REF, 'New project', 'new.projects.test'));
        $project = PlatformProject::query()->where('ref', self::REF)->firstOrFail();

        $this->assertSame(['failed', 'migrate'], [$operation->status, $operation->step]);
        $this->assertSame('failed', $project->status);
        $this->assertStringContainsString('seeding failed', (string) $operation->error);
        $this->assertStringNotContainsString((string) $project->db_password, (string) $operation->error);
        $this->atHost('new.projects.test')->getJson('/up')->assertStatus(503);

        $this->assertSame(0, Artisan::call('projects:create', ['ref' => self::REF, '--resume' => true]), Artisan::output());

        $this->assertSame(['done', 'activate'], [$operation->refresh()->status, $operation->step]);
        $this->assertSame('active', $project->refresh()->status);
        $this->assertSame([self::REF], $this->migrator->migrated, 'migrated once');
        $this->assertSame([self::REF], $this->projectSeeder->seeded, 'seeded once');
    }

    public function test_a_migration_seeds_only_a_project_that_has_no_reference_data(): void
    {
        $project = $this->created();
        $this->assertSame([self::REF], $this->projectSeeder->seeded);

        // A seeded project: migrated, asked "only when missing", not seeded again.
        $this->assertSame(0, Artisan::call('projects:migrate', ['ref' => self::REF]), Artisan::output());
        $this->assertSame([self::REF], $this->projectSeeder->seeded);
        $this->assertSame([self::REF, true], end($this->projectSeeder->calls));

        // A project created before the step existed: its next migration brings the reference data.
        $this->projectSeeder->seeded = [];
        $this->assertSame(0, Artisan::call('projects:migrate', ['--all' => true]), Artisan::output());
        $this->assertSame([self::REF], $this->projectSeeder->seeded, 'the installation, migrated too, is seeded by app:init only');
        $this->assertSame(1, ProjectOperation::query()->where('type', 'migrate')->where('status', 'done')->where('project_id', '!=', $project->id)->count());

        $operation = ProjectOperation::query()->where('project_id', $project->id)->where('type', 'migrate')->latest('id')->firstOrFail();
        $this->assertSame(['done', 'seed'], [$operation->status, $operation->step]);
        $this->assertSame('active', $project->refresh()->status);
    }

    public function test_a_migration_whose_seeding_fails_is_reported_and_leaves_the_project_as_it_was(): void
    {
        $project = $this->created();
        $this->projectSeeder->seeded = [];
        $this->projectSeeder->failOnce = true;

        $this->assertSame(1, Artisan::call('projects:migrate', ['ref' => self::REF]));

        $operation = ProjectOperation::query()->where('project_id', $project->id)->where('type', 'migrate')->latest('id')->firstOrFail();
        $this->assertSame(['failed', 'migrate'], [$operation->status, $operation->step]);
        $this->assertStringNotContainsString((string) $project->db_password, (string) $operation->error);
        $this->assertSame('active', $project->refresh()->status);

        $this->assertSame('done', $this->provisioner()->run($operation)->status);
        $this->assertSame([self::REF], $this->projectSeeder->seeded);
    }

    /**
     * The cluster is in memory: once built, the project is pointed at the
     * database of the tests, where an administrator can really be created.
     */
    private function pointTheNewProjectAtTheTestDatabase(): void
    {
        $test = (array) config('database.connections.'.config('database.default'));

        Event::listen(OperationStepStarting::class, function (OperationStepStarting $event) use ($test): void {
            if ($event->step === 'activate') {
                PlatformProject::query()->where('ref', self::REF)->firstOrFail()->forceFill([
                    'db_host' => (string) $test['host'],
                    'db_port' => (string) $test['port'],
                    'db_name' => (string) $test['database'],
                    'db_username' => (string) $test['username'],
                    'db_password' => (string) $test['password'],
                ])->save();
            }
        });
    }

    public function test_a_creation_can_end_with_the_first_administrator_of_the_project(): void
    {
        $this->pointTheNewProjectAtTheTestDatabase();
        Role::findOrCreate('admin', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $exit = Artisan::call('projects:create', [
            'ref' => self::REF, 'name' => 'New project', '--host' => 'new.projects.test',
            '--admin-email' => 'Owner@Customer.test', '--admin-name' => 'Awa Ndiaye',
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('provision done', $output);
        $this->assertStringContainsString('Administrator owner@customer.test of project '.self::REF.' created', $output);
        $this->assertSame(1, preg_match('/^([A-Za-z0-9]{24})\s*$/m', $output, $match), $output);

        $user = User::query()->where('email', 'owner@customer.test')->firstOrFail();
        $this->assertTrue($user->hasRole('admin'));
        $this->assertSame(['Awa', 'Ndiaye'], [$user->first_name, $user->last_name]);
        $this->assertTrue(Hash::check($match[1], (string) $user->password));
        $this->assertStringNotContainsString($match[1], (string) json_encode(ProjectOperation::query()->get()->toArray()));
    }

    public function test_a_project_is_kept_when_its_administrator_cannot_be_created(): void
    {
        // No admin role in the database the project is pointed at.
        $this->pointTheNewProjectAtTheTestDatabase();

        $exit = Artisan::call('projects:create', ['ref' => self::REF, 'name' => 'New project', '--host' => 'new.projects.test', '--admin-email' => 'owner@customer.test']);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('The project is created, its administrator is not', $output);
        $this->assertStringContainsString('projects:admin:create '.self::REF.' owner@customer.test', $output);
        $this->assertSame('active', PlatformProject::query()->where('ref', self::REF)->value('status'));
        $this->assertSame(0, User::query()->count());
    }

    public function test_an_invalid_admin_email_stops_the_creation_before_anything_exists(): void
    {
        $exit = Artisan::call('projects:create', ['ref' => self::REF, 'name' => 'New project', '--host' => 'new.projects.test', '--admin-email' => 'not-an-email']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--admin-email', Artisan::output());
        $this->assertFalse(PlatformProject::query()->where('ref', self::REF)->exists());
        $this->assertSame([], $this->cluster->databases);
        $this->assertSame([], $this->projectSeeder->calls);
    }
}
