<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Projects\Project;
use App\Projects\ProjectContext;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

/**
 * ProjectContext without any database work of its own: the registry is not
 * involved, the projects are built by hand. (No RefreshDatabase on purpose: a
 * switch that changes a connection purges it, which would drop the
 * transaction of the test.)
 */
class ProjectContextTest extends TestCase
{
    private function context(): ProjectContext
    {
        return $this->app->make(ProjectContext::class);
    }

    private function projectB(): Project
    {
        $base = $this->context()->base();

        return new Project(
            id: 2,
            ref: str_repeat('b', 20),
            name: 'Project B',
            status: Project::STATUS_ACTIVE,
            dbHost: $base->dbHost,
            dbPort: $base->dbPort,
            dbName: 'project_b_does_not_exist',
            dbUsername: $base->dbUsername,
            dbPassword: 'secret-b',
            dbReadHost: null,
            storageRoot: storage_path('app/projects/'.str_repeat('b', 20)),
            cachePrefix: 'project_b_',
            issuer: 'https://b.projects.test/auth/v1',
            corsOrigins: ['https://app-b.test'],
            statefulDomains: ['app-b.test'],
            domains: ['b.projects.test'],
        );
    }

    public function test_single_mode_describes_the_current_configuration_and_changes_nothing(): void
    {
        $this->assertSame('single', config('projects.mode'));
        $this->assertSame('single', $this->context()->mode());

        $base = $this->context()->current();
        $connection = config('database.connections.'.config('database.default'));

        $this->assertSame($connection['database'], $base->dbName);
        $this->assertSame((string) $connection['host'], $base->dbHost);
        $this->assertSame((string) $connection['port'], $base->dbPort);
        $this->assertSame($connection['username'], $base->dbUsername);
        $this->assertSame(config('app.name'), $base->name);
        $this->assertSame(config('supabase-auth.jwt.issuer'), $base->issuer);
        $this->assertSame(config('cache.prefix'), $base->cachePrefix);
        $this->assertSame(Project::deriveRef($base->dbHost, $base->dbPort, $base->dbName), $base->ref);
        $this->assertTrue(Project::isValidRef($base->ref));
        $this->assertTrue($base->isActive());

        $before = config()->all();
        $seen = $this->context()->run($this->projectB(), function () use ($before): string {
            $this->assertSame($before, config()->all(), 'single mode never touches the configuration');

            return $this->context()->current()->ref;
        });

        $this->assertSame(str_repeat('b', 20), $seen);
        $this->assertSame($before, config()->all());
        $this->assertSame($base->ref, $this->context()->current()->ref);
        $this->assertSame(0, $this->context()->depth());
    }

    public function test_run_applies_the_project_and_restores_the_configuration_even_when_it_throws(): void
    {
        config(['projects.mode' => 'registry']);
        $before = config()->all();
        $b = $this->projectB();

        try {
            $this->context()->run($b, function () use ($b): void {
                $this->assertSame($b->dbName, config('database.connections.pgsql.database'));
                $this->assertSame('secret-b', config('database.connections.pgsql.password'));
                $this->assertSame($b->dbName, config('database.connections.pgsql_read.database'));
                $this->assertSame($b->dbName, config('database.connections.pgsql_log.database'));
                $this->assertNull(config('database.connections.pgsql.url'));
                $this->assertSame('https://b.projects.test/auth/v1', config('supabase-auth.jwt.issuer'));
                $this->assertSame('project_b_', config('cache.prefix'));
                $this->assertSame($b->ref, $this->context()->current()->ref);

                throw new RuntimeException('boom');
            });
            $this->fail('The exception was swallowed.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        // The repository cannot drop a key: one added meanwhile comes back as
        // null, which config() reads exactly like a missing key.
        $this->assertSame($before, array_filter(config()->all(), static fn (mixed $value): bool => $value !== null));
        $this->assertSame(0, $this->context()->depth());
        $this->assertNotSame($b->ref, $this->context()->current()->ref);
    }

    public function test_contexts_nest_and_each_one_restores_the_previous(): void
    {
        config(['projects.mode' => 'registry']);
        $b = $this->projectB();
        $c = new Project(3, str_repeat('c', 20), 'C', Project::STATUS_ACTIVE, $b->dbHost, $b->dbPort, 'project_c_does_not_exist', $b->dbUsername, 'secret-c', cachePrefix: 'project_c_');

        $this->context()->run($b, function () use ($c, $b): void {
            $this->context()->run($c, function () use ($c): void {
                $this->assertSame('project_c_does_not_exist', config('database.connections.pgsql.database'));
                $this->assertSame($c->ref, $this->context()->current()->ref);
            });

            $this->assertSame($b->dbName, config('database.connections.pgsql.database'));
            $this->assertSame('project_b_', config('cache.prefix'));
            $this->assertSame($b->ref, $this->context()->current()->ref);
        });
    }

    public function test_the_same_cache_key_does_not_leak_between_two_contexts(): void
    {
        Cache::extend('prefixed-array', fn () => new Repository(new class extends ArrayStore
        {
            private string $keyPrefix = '';

            public function setPrefix(string $prefix): void
            {
                $this->keyPrefix = $prefix;
            }

            public function getPrefix(): string
            {
                return $this->keyPrefix;
            }

            public function get($key)
            {
                return parent::get($this->keyPrefix.$key);
            }

            public function put($key, $value, $seconds)
            {
                return parent::put($this->keyPrefix.$key, $value, $seconds);
            }

            public function forget($key)
            {
                return parent::forget($this->keyPrefix.$key);
            }
        }));
        config(['cache.stores.prefixed-array' => ['driver' => 'prefixed-array'], 'cache.default' => 'prefixed-array', 'projects.mode' => 'registry']);

        $base = $this->context()->base();
        $b = $this->projectB();
        $c = new Project(3, str_repeat('c', 20), 'C', Project::STATUS_ACTIVE, $b->dbHost, $b->dbPort, 'project_c_does_not_exist', $b->dbUsername, null, cachePrefix: 'project_c_');

        // The user n° 5 exists in every project.
        $this->context()->run($b, function (): void {
            Cache::put('users.5.profile', 'Alice of B', 60);
            $this->assertSame('Alice of B', Cache::get('users.5.profile'));
        });

        $this->context()->run($c, function (): void {
            $this->assertNull(Cache::get('users.5.profile'), 'the entry of project B is invisible to project C');
            Cache::put('users.5.profile', 'Carol of C', 60);
        });

        $this->assertNull(Cache::get('users.5.profile'), 'nor to the installation itself');
        $this->assertSame((string) $base->cachePrefix, (string) config('cache.prefix'));

        $this->context()->run($b, fn () => $this->assertSame('Alice of B', Cache::get('users.5.profile')));
        $this->context()->run($c, fn () => $this->assertSame('Carol of C', Cache::get('users.5.profile')));
    }

    public function test_cors_origins_and_stateful_domains_are_the_projects_own(): void
    {
        config(['projects.mode' => 'registry']);
        $origins = config('cors.allowed_origins');
        $stateful = config('sanctum.stateful');

        $this->context()->run($this->projectB(), function (): void {
            $this->assertSame(['https://app-b.test'], config('cors.allowed_origins'));
            // What it declared, and its own host: a front on the address of the project needs nothing declared.
            $this->assertSame(['app-b.test', 'b.projects.test'], config('sanctum.stateful'));
        });

        $this->assertSame($origins, config('cors.allowed_origins'));
        $this->assertSame($stateful, config('sanctum.stateful'));
    }

    public function test_local_disks_move_under_the_storage_root_of_the_project(): void
    {
        config(['projects.mode' => 'registry']);
        $b = $this->projectB();
        $before = config('filesystems.disks.local.root');

        $this->assertStringStartsWith((string) config('projects.storage_base_root'), (string) $before);

        $this->context()->run($b, function () use ($b, $before): void {
            $root = (string) config('filesystems.disks.local.root');
            $this->assertStringStartsWith((string) $b->storageRoot, $root);
            $this->assertNotSame($before, $root);
        });

        $this->assertSame($before, config('filesystems.disks.local.root'));
    }

    public function test_a_project_without_prefix_or_root_never_shares_those_of_the_installation(): void
    {
        config(['projects.mode' => 'registry']);
        $base = $this->context()->base();
        $b = $this->projectB();
        $bare = new Project(
            id: 4,
            ref: str_repeat('d', 20),
            name: 'Project D',
            status: Project::STATUS_ACTIVE,
            dbHost: $b->dbHost,
            dbPort: $b->dbPort,
            dbName: $b->dbName,
            dbUsername: $b->dbUsername,
            dbPassword: null,
        );
        $baseRoot = (string) config('filesystems.disks.local.root');

        $this->context()->run($bare, function () use ($base, $baseRoot): void {
            $this->assertNotSame((string) $base->cachePrefix, (string) config('cache.prefix'));
            $this->assertStringContainsString(str_repeat('d', 20), (string) config('cache.prefix'));
            $this->assertNotSame($baseRoot, (string) config('filesystems.disks.local.root'));
            $this->assertStringContainsString(str_repeat('d', 20), (string) config('filesystems.disks.local.root'));
        });

        $this->assertSame((string) $base->cachePrefix, (string) config('cache.prefix'));
        $this->assertSame($baseRoot, (string) config('filesystems.disks.local.root'));
    }
}
