<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectDomain;
use App\Models\Platform\ProjectOrigin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The platform registry lives in the test database: the `platform`
 * connection shares the PDO of the default one, so everything the registry
 * writes (tables included) is rolled back with the transaction of the test.
 * No PostgreSQL database is created.
 */
abstract class ProjectsTestCase extends TestCase
{
    use RefreshDatabase;

    private ?string $requestHost = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sharePlatformConnection();
    }

    protected function sharePlatformConnection(): void
    {
        $pdo = DB::connection()->getPdo();
        $platform = DB::connection('platform');

        $platform->setPdo($pdo)->setReadPdo($pdo);

        // The shared PDO is already inside the transaction of the test: the
        // platform connection must know it, so its own transactions (the
        // migrator's, the install's) become savepoints instead of a second
        // BEGIN.
        $level = DB::connection()->transactionLevel();
        (function (int $level): void {
            $this->transactions = $level;
        })->call($platform, $level);
    }

    protected function installPlatform(): void
    {
        $this->assertSame(0, Artisan::call('platform:install'));
    }

    /**
     * A project of the registry that uses the database of the tests (so that
     * switching to it never purges the connection of the test).
     *
     * @param  list<string>  $cors
     * @param  list<string>  $stateful
     */
    protected function registerProject(string $letter, string $host, string $status = 'active', array $cors = [], array $stateful = []): PlatformProject
    {
        $connection = (array) config('database.connections.'.config('database.default'));

        $project = PlatformProject::query()->create([
            'ref' => str_repeat($letter, 20),
            'name' => 'Project '.strtoupper($letter),
            'status' => $status,
            'db_host' => (string) $connection['host'],
            'db_port' => (string) $connection['port'],
            'db_name' => (string) $connection['database'],
            'db_username' => (string) $connection['username'],
            'db_password' => (string) $connection['password'],
        ]);

        ProjectDomain::query()->create(['project_id' => $project->id, 'host' => $host, 'is_primary' => true]);

        foreach ($cors as $origin) {
            ProjectOrigin::query()->create(['project_id' => $project->id, 'kind' => 'cors', 'origin' => $origin]);
        }

        foreach ($stateful as $domain) {
            ProjectOrigin::query()->create(['project_id' => $project->id, 'kind' => 'stateful', 'origin' => $domain]);
        }

        return $project;
    }

    /**
     * @param  array<string, string>  $server
     */
    protected function atHost(string $host, array $server = []): static
    {
        $this->requestHost = $host;

        return $this->withServerVariables(['HTTP_HOST' => $host] + $server);
    }

    /**
     * Symfony takes the host from the URL of the request (HTTP_HOST alone is
     * overwritten): a relative path is sent to the host chosen by atHost().
     */
    protected function prepareUrlForRequest($uri)
    {
        if ($this->requestHost !== null && ! str_starts_with((string) $uri, 'http')) {
            return 'http://'.$this->requestHost.'/'.ltrim((string) $uri, '/');
        }

        return parent::prepareUrlForRequest($uri);
    }
}
