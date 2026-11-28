<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\PlatformProject;
use App\Platform\Provisioning\DatabaseProvisioner;
use App\Platform\Provisioning\PostgresDatabaseProvisioner;
use App\Platform\Provisioning\ProjectMigrator;
use App\Platform\Provisioning\ProjectProvisioner;
use App\Platform\Provisioning\ProjectSeeder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Platform\Support\FakeDatabaseProvisioner;
use Tests\Feature\Platform\Support\FakeProjectMigrator;
use Tests\Feature\Platform\Support\FakeProjectSeeder;

/**
 * Provisioning with a cluster in memory, a fake migrator and a fake seeder: no PostgreSQL
 * database or role is created, the registry is rolled back with the test.
 */
abstract class ProvisioningTestCase extends PlatformApiTestCase
{
    protected const REF = 'k3x9a7q2m5z8w1c4v6b0';

    protected FakeDatabaseProvisioner $cluster;

    protected FakeProjectMigrator $migrator;

    protected FakeProjectSeeder $projectSeeder;

    protected string $storageRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cluster = new FakeDatabaseProvisioner;
        $this->migrator = new FakeProjectMigrator;
        $this->app->instance(DatabaseProvisioner::class, $this->cluster);
        $this->projectSeeder = new FakeProjectSeeder;
        $this->app->instance(ProjectMigrator::class, $this->migrator);
        $this->app->instance(ProjectSeeder::class, $this->projectSeeder);

        $this->storageRoot = storage_path('framework/testing/projects-'.bin2hex(random_bytes(6)));
        config([
            'projects.storage_base_root' => $this->storageRoot,
            // A role of its own, as provisioning requires (never connected: the cluster is the fake).
            'database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.username' => 'platform_admin_of_the_tests',
        ]);

        // Every S3 disk of the installation is a local double: a purge never
        // reaches a real bucket (none in CI, a shared one on a workstation).
        foreach ((array) config('filesystems.disks', []) as $name => $disk) {
            if (is_array($disk) && ($disk['driver'] ?? null) === 's3') {
                Storage::fake((string) $name);
            }
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->storageRoot);

        parent::tearDown();
    }

    protected function provisioner(): ProjectProvisioner
    {
        return $this->app->make(ProjectProvisioner::class);
    }

    protected function created(string $ref = self::REF, string $host = 'new.projects.test'): PlatformProject
    {
        $operation = $this->provisioner()->run($this->provisioner()->request($ref, 'New project', $host));
        $this->assertSame('done', $operation->status, (string) $operation->error);

        return PlatformProject::query()->where('ref', $ref)->firstOrFail();
    }
}
