<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Branches\BranchConnection;
use App\Branches\BranchManager;
use App\Models\DatabaseBranch;
use App\Platform\Backup\DatabaseDumper;
use App\Platform\Provisioning\DatabaseProvisioner;
use App\Platform\Provisioning\PostgresDatabaseProvisioner;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Platform\Support\FakeDatabaseDumper;
use Tests\Feature\Platform\Support\FakeDatabaseProvisioner;

/**
 * Database branches in registry mode: the registry of the branches is the
 * platform one, a branch belongs to the project that created it and no other
 * project sees, compares or drops it. The cluster is in memory.
 */
class ProjectBranchesTest extends PlatformApiTestCase
{
    private FakeDatabaseProvisioner $cluster;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cluster = new FakeDatabaseProvisioner;
        $this->app->instance(DatabaseProvisioner::class, $this->cluster);
        $this->app->instance(DatabaseDumper::class, new FakeDatabaseDumper);
        $this->app->scoped(BranchConnection::class, fn ($app) => new class($app['db'], $app['config']) extends BranchConnection
        {
            public function using(DatabaseBranch $branch, callable $callback): mixed
            {
                return $callback(DB::connection());
            }
        });

        config(['database.connections.'.PostgresDatabaseProvisioner::CONNECTION.'.username' => 'cluster_admin']);
    }

    public function test_a_branch_lives_in_the_platform_registry_and_belongs_to_its_project(): void
    {
        $this->assertTrue(Schema::connection('platform')->hasTable('database_branches'));
        $this->assertSame('platform', (new DatabaseBranch)->getConnectionName());

        $this->registerProject('a', 'a.projects.test');
        $this->registerProject('b', 'b.projects.test');

        $this->inProject('a', fn (BranchManager $branches) => $branches->create('feature-a', false, 'admin@a.test'));

        $branch = DatabaseBranch::query()->firstOrFail();
        $this->assertSame(str_repeat('a', 20), $branch->project_ref);

        // Project B does not see it, cannot use, compare or name it; the same name is free there.
        $this->inProject('b', function (BranchManager $branches): void {
            $this->assertCount(0, $branches->list());
            $this->assertNull($branches->find('feature-a'));
            $this->assertNull($branches->usable('feature-a'));
            $branches->create('feature-a', false, 'admin@b.test');
            $this->assertCount(1, $branches->list());
        });

        $this->inProject('a', function (BranchManager $branches): void {
            $this->assertCount(1, $branches->list());
            $this->assertSame('admin@a.test', $branches->usable('feature-a')?->created_by);
        });

        $this->assertCount(2, $this->cluster->databases);

        // The commands name the project.
        $this->assertSame(1, Artisan::call('branches:list'));
        $this->assertSame(1, Artisan::call('branches:list', ['--project' => str_repeat('z', 20)]));
        $this->assertSame(0, Artisan::call('branches:list', ['--project' => str_repeat('b', 20)]));
        $this->assertSame(0, Artisan::call('branches:delete', ['name' => 'feature-a', '--project' => str_repeat('b', 20), '--force' => true]));
        $this->assertCount(1, $this->cluster->databases);
        $this->assertSame('ready', $branch->refresh()->status);

        // The scheduled purge looks at every project.
        $branch->forceFill(['expires_at' => now()->subHour()])->save();
        $this->assertSame(0, Artisan::call('branches:prune'));
        $this->assertSame('deleted', $branch->refresh()->status);
        $this->assertSame([], $this->cluster->databases);
    }

    /**
     * @param  callable(BranchManager): mixed  $work
     */
    private function inProject(string $letter, callable $work): void
    {
        $project = $this->app->make(ProjectRegistry::class)->findByRef(str_repeat($letter, 20));
        $this->assertNotNull($project);

        $this->app->make(ProjectContext::class)->run($project, fn () => $work($this->app->make(BranchManager::class)));
    }
}
