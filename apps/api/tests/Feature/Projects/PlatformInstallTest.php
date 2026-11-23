<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectDomain;
use App\Models\Platform\ProjectOrigin;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class PlatformInstallTest extends ProjectsTestCase
{
    public function test_it_registers_the_current_installation_as_the_first_project(): void
    {
        $this->installPlatform();

        $base = $this->app->make(ProjectContext::class)->base();
        $project = $this->app->make(ProjectRegistry::class)->findByRef($base->ref);

        $this->assertNotNull($project);
        $this->assertSame(1, PlatformProject::query()->count());
        $this->assertNotNull($project->id);
        $this->assertSame($base->dbName, $project->dbName);
        $this->assertSame($base->dbHost, $project->dbHost);
        $this->assertSame($base->dbPassword, $project->dbPassword);
        $this->assertSame($base->issuer, $project->issuer);
        $this->assertSame($base->cachePrefix, $project->cachePrefix);
        $this->assertEqualsCanonicalizing($base->corsOrigins, $project->corsOrigins);
        $this->assertEqualsCanonicalizing($base->statefulDomains, $project->statefulDomains);
        $this->assertEqualsCanonicalizing($base->domains, $project->domains);
        $this->assertTrue($project->isActive());
    }

    public function test_the_database_password_is_stored_encrypted(): void
    {
        $this->installPlatform();

        $raw = (string) DB::connection('platform')->table('projects')->value('db_password');

        $this->assertNotSame('', $raw);
        $this->assertNotSame((string) config('database.connections.pgsql.password'), $raw);
        $this->assertSame((string) config('database.connections.pgsql.password'), PlatformProject::query()->firstOrFail()->db_password);
    }

    public function test_it_can_be_run_again_without_duplicating_or_overwriting_anything(): void
    {
        $this->installPlatform();
        PlatformProject::query()->update(['name' => 'Renamed by an administrator']);

        $counts = [PlatformProject::query()->count(), ProjectDomain::query()->count(), ProjectOrigin::query()->count()];

        $this->assertSame(0, Artisan::call('platform:install'));
        $this->assertStringContainsString('Already registered', Artisan::output());

        $this->assertSame($counts, [PlatformProject::query()->count(), ProjectDomain::query()->count(), ProjectOrigin::query()->count()]);
        $this->assertSame('Renamed by an administrator', PlatformProject::query()->firstOrFail()->name);
    }
}
