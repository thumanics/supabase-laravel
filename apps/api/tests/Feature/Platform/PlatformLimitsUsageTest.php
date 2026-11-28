<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;
use App\Models\Platform\ProjectUsageDaily;
use App\Models\User;
use App\Platform\PlatformLimits;
use App\Platform\Usage\ProjectUsageCollector;
use App\Projects\ProjectContext;
use App\Projects\ProjectLimitReached;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectUserGuard;
use App\Services\Studio\FeatureConflict;
use App\Services\Studio\PlatformFeatures;
use App\Services\Studio\PlatformSettings;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * Steps 10 and 11: settings by scope (limits of the platform a project cannot
 * go over) and the daily usage checked against them.
 */
class PlatformLimitsUsageTest extends PlatformApiTestCase
{
    private PlatformProject $a;

    private PlatformProject $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->registerProject('a', 'a.projects.test');
        $this->b = $this->registerProject('b', 'b.projects.test');
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function inside(PlatformProject $project, \Closure $callback): mixed
    {
        return $this->app->make(ProjectContext::class)->run(
            $this->app->make(ProjectRegistry::class)->toProject($project->refresh()->unsetRelations()),
            $callback,
        );
    }

    public function test_limits_are_the_defaults_of_the_installation_overridden_per_project(): void
    {
        $none = ['allowed_features' => null, 'max_storage_bytes' => null, 'max_users' => null];
        $this->api('GET', "/projects/{$this->a->ref}/limits")->assertOk()->assertJsonPath('data.effective', $none);

        $this->api('PUT', '/settings', ['default_limits' => ['max_users' => 50, 'allowed_features' => ['storage', 'realtime']], 'base_domain' => 'projects.test'])
            ->assertOk()
            ->assertJsonPath('data.default_limits.max_users', 50)
            ->assertJsonPath('data.base_domain', 'projects.test');

        $this->api('PUT', "/projects/{$this->a->ref}/limits", ['limits' => ['max_users' => 5, 'max_storage_bytes' => 1000]])
            ->assertOk()
            ->assertJsonPath('data.effective', ['allowed_features' => ['storage', 'realtime'], 'max_storage_bytes' => 1000, 'max_users' => 5])
            ->assertJsonPath('data.own', ['max_storage_bytes' => 1000, 'max_users' => 5]);

        // The other project keeps the defaults; the journal says who changed what.
        $this->api('GET', "/projects/{$this->b->ref}/limits")->assertOk()->assertJsonPath('data.effective.max_users', 50)->assertJsonPath('data.own', null);
        $this->api('GET', "/projects/{$this->a->ref}")->assertOk()->assertJsonPath('data.limits.max_users', 5);
        $this->assertSame(1, ProjectOperation::query()->where('project_id', $this->a->id)->where('type', 'limits')->count());

        $this->api('PUT', "/projects/{$this->a->ref}/limits", ['limits' => ['max_users' => -1]])->assertStatus(422);
        $this->api('PUT', "/projects/{$this->a->ref}/limits", ['limits' => ['allowed_features' => ['nope']]])->assertStatus(422);
        $this->api('PUT', '/settings', ['base_domain' => 'Not A Domain'])->assertStatus(422);
        $this->api('PUT', "/projects/{$this->a->ref}/limits", ['limits' => null])->assertOk()->assertJsonPath('data.effective.max_users', 50);
    }

    public function test_a_project_cannot_run_a_brick_the_platform_does_not_allow(): void
    {
        $this->a->forceFill(['limits' => ['allowed_features' => ['storage']]])->save();
        $features = $this->app->make(PlatformFeatures::class);

        $this->inside($this->a, function () use ($features): void {
            $this->assertTrue($features->enabled('storage'));
            $this->assertFalse($features->enabled('realtime'));
            $this->assertFalse($features->enabled('graphql'));
            $this->assertFalse((bool) config('realtime.enabled'), 'the package flag is cut too');
            $this->assertFalse((bool) config('graphql.enabled'));
            $this->assertContains('studio-realtime', $features->hiddenMenuSlugs(true));

            // Its own administrator cannot switch it back on.
            try {
                $features->switch('realtime', PlatformFeatures::ALL);
                $this->fail('A brick outside the limits was switched on.');
            } catch (FeatureConflict $e) {
                $this->assertSame(FeatureConflict::PLATFORM, $e->reason);
                $this->assertSame(['realtime'], $e->related);
            }

            $this->assertFalse($features->enabled('realtime'));
        });

        // Project B and the installation are not capped.
        $this->inside($this->b, fn () => $this->assertTrue($features->allowedByPlatform('realtime')));
        $this->assertTrue($features->allowedByPlatform('realtime'));
        $this->assertNull(config('projects.current_limits'));
    }

    public function test_a_project_cannot_create_more_accounts_than_its_limit(): void
    {
        $existing = User::query()->count();
        $this->a->forceFill(['limits' => ['max_users' => $existing + 1]])->save();

        $this->inside($this->a, function (): void {
            User::factory()->create();

            try {
                User::factory()->create();
                $this->fail('An account beyond the limit was created.');
            } catch (ProjectLimitReached $e) {
                $this->assertSame('max_users', $e->limit);
                $this->assertSame(403, $e->render()->getStatusCode());
                $this->assertSame('project_limit_reached', $e->render()->getData(true)['code']);
            }
        });

        $this->assertSame($existing + 1, User::query()->count());

        // No limit outside the project (same database in the tests): the installation still creates accounts.
        User::factory()->create();
        $this->assertSame($existing + 2, User::query()->count());
    }

    public function test_the_storage_ceiling_of_a_project_is_what_the_storage_package_enforces(): void
    {
        $this->a->forceFill(['limits' => ['max_storage_bytes' => 4096]])->save();

        $this->assertSame(4096, $this->inside($this->a, fn () => config('supabase-storage.max_total_bytes')));
        $this->assertNull($this->inside($this->b, fn () => config('supabase-storage.max_total_bytes')));
        $this->assertNull(config('supabase-storage.max_total_bytes'), 'restored once the project is left');
    }

    public function test_limits_follow_the_cached_host_resolution(): void
    {
        $registry = $this->app->make(ProjectRegistry::class);
        $this->assertNull($registry->findByHost('a.projects.test')?->limits['max_users']);

        $this->api('PUT', "/projects/{$this->a->ref}/limits", ['limits' => ['max_users' => 3]])->assertOk();
        $this->assertSame(3, $registry->findByHost('a.projects.test')?->limits['max_users']);

        $this->api('PUT', '/settings', ['default_limits' => ['max_storage_bytes' => 777]])->assertOk();
        $this->assertSame(777, $registry->findByHost('b.projects.test')?->limits['max_storage_bytes']);
    }

    public function test_usage_is_collected_per_project_and_checked_against_the_limits(): void
    {
        $day = Carbon::now()->startOfDay();
        User::factory()->create();
        $users = User::query()->count();

        DB::table('studio_metric_buckets')->insert([
            ['bucket_start' => $day->copy()->addHours(1), 'route' => 'api/ping', 'status_class' => 2, 'count' => 40, 'sum_ms' => 1],
            ['bucket_start' => $day->copy()->addHours(2), 'route' => 'api/ping', 'status_class' => 4, 'count' => 2, 'sum_ms' => 1],
            // Yesterday, and the row of the totals: not of the day.
            ['bucket_start' => $day->copy()->subHours(3), 'route' => 'api/ping', 'status_class' => 2, 'count' => 1000, 'sum_ms' => 1],
            ['bucket_start' => '1970-01-01 00:00:00+00', 'route' => 'api/ping', 'status_class' => 2, 'count' => 5000, 'sum_ms' => 1],
        ]);

        $this->a->forceFill(['limits' => ['max_users' => 0]])->save();

        $exit = Artisan::call('projects:collect-usage', ['--all' => true]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('over limits: max_users', $output);

        $row = ProjectUsageDaily::query()->where('project_id', $this->a->id)->firstOrFail();
        $this->assertSame(42, $row->api_requests);
        $this->assertSame($users, $row->users);
        $this->assertGreaterThan(0, $row->db_bytes);
        $this->assertSame(['max_users'], $row->over_limits);
        $this->assertSame([], ProjectUsageDaily::query()->where('project_id', $this->b->id)->firstOrFail()->over_limits);

        // Rerunnable: one row per project and day.
        $this->assertSame(0, Artisan::call('projects:collect-usage', ['ref' => $this->a->ref]));
        $this->assertSame(1, ProjectUsageDaily::query()->where('project_id', $this->a->id)->count());

        $this->api('GET', "/projects/{$this->a->ref}/usage")
            ->assertOk()
            ->assertJsonPath('data.days.0.api_requests', 42)
            ->assertJsonPath('data.days.0.over_limits', ['max_users'])
            ->assertJsonPath('data.limits.max_users', 0);
        $this->api('GET', "/projects/{$this->a->ref}")->assertOk()->assertJsonPath('data.over_limits', ['max_users']);

        // A suspended project is not measured; the context is left.
        $this->b->forceFill(['status' => 'suspended'])->save();
        $this->assertSame(1, Artisan::call('projects:collect-usage', ['ref' => $this->b->ref]));
        $this->assertSame(0, $this->app->make(ProjectContext::class)->depth());
        $this->assertSame(1, Artisan::call('projects:collect-usage'));
    }

    public function test_the_tick_starts_the_daily_usage_and_backup_at_their_time_only(): void
    {
        config(['projects.usage.at' => '23:55', 'projects.backup.at' => '']);
        Process::fake(fn (PendingProcess $process) => Process::result());

        $this->travelTo(now()->setTime(10, 17));
        $this->assertSame(0, Artisan::call('projects:schedule-run'), Artisan::output());
        $this->assertSame(0, ProjectUsageDaily::query()->count());

        $this->travelTo(now()->setTime(23, 55));
        $this->assertSame(0, Artisan::call('projects:schedule-run'), Artisan::output());
        $this->assertSame(3, ProjectUsageDaily::query()->count(), 'the installation and both projects');
    }

    public function test_the_keys_of_a_project_are_managed_from_the_console_api(): void
    {
        $created = $this->api('POST', "/projects/{$this->a->ref}/keys", ['name' => 'web', 'kind' => 'publishable'])->assertCreated();
        $key = (string) $created->json('data.key');
        $this->assertStringStartsWith('sl_pk_', $key);

        $list = $this->api('GET', "/projects/{$this->a->ref}/keys")->assertOk();
        $this->assertStringNotContainsString($key, (string) $list->getContent());
        $this->assertSame([], $this->api('GET', "/projects/{$this->b->ref}/keys")->json('data'));

        // Another project cannot revoke it.
        $this->api('DELETE', "/projects/{$this->b->ref}/keys/".$created->json('data.id'))->assertNotFound();
        $this->api('DELETE', "/projects/{$this->a->ref}/keys/".$created->json('data.id'))->assertOk();
        $this->assertNotNull($this->api('GET', "/projects/{$this->a->ref}/keys")->json('data.0.revoked_at'));
        $this->api('POST', "/projects/{$this->a->ref}/keys", ['name' => 'x', 'kind' => 'admin'])->assertStatus(422);

        $this->api('GET', "/projects/{$this->a->ref}/operations")->assertOk()->assertJsonPath('data.0.type', 'key_revoke');
        $this->assertSame(PlatformLimits::KEYS, array_keys((array) $this->api('GET', '/settings')->json('data.default_limits')));
    }

    public function test_a_forbidden_brick_stays_cut_when_the_settings_of_the_project_cannot_be_read(): void
    {
        config(['realtime.enabled' => true, 'graphql.enabled' => true]);
        $this->a->forceFill(['limits' => ['allowed_features' => ['storage']]])->save();

        // The settings of the project fail to apply (PlatformSettings::apply() swallows it): nothing of PlatformFeatures runs.
        $this->app->bind(PlatformFeatures::class, static fn () => throw new \RuntimeException('the settings cannot be read'));

        $this->inside($this->a, function (): void {
            $this->assertFalse(config('realtime.enabled'), 'the package flag of a forbidden brick is cut from the registry alone');
            $this->assertFalse(config('graphql.enabled'));
            $this->assertFalse(config('features.realtime'));
            $this->assertFalse(config('features.chat'));
            $this->assertNotFalse(config('features.storage'));

            // Applied again by each request (ApplyPlatformSettings), still failing: still cut.
            config(['graphql.enabled' => true, 'realtime.enabled' => true, 'features.realtime' => true]);
            $this->app->make(PlatformSettings::class)->apply();
            $this->assertFalse(config('graphql.enabled'));
            $this->assertFalse(config('realtime.enabled'));
            $this->assertFalse(config('features.realtime'));
        });

        // Nothing leaks into a project that is allowed everything, nor into the installation.
        $this->inside($this->b, function (): void {
            $this->assertTrue(config('realtime.enabled'));
            $this->assertNotFalse(config('features.realtime'));
        });
        $this->assertTrue(config('realtime.enabled'));
        $this->assertTrue(config('graphql.enabled'));
    }

    public function test_the_database_of_a_project_refuses_an_account_beyond_the_limit_whatever_inserts_it(): void
    {
        $existing = User::query()->count();
        $this->api('PUT', "/projects/{$this->a->ref}/limits", ['limits' => ['max_users' => $existing + 1]])->assertOk();
        $this->assertSame($existing + 1, (int) DB::table('_platform.limits')->where('key', 'max_users')->value('value'));

        $this->inside($this->a, function (): void {
            // Past the listener of the application (as an insert that is not Eloquent's, or the loser of a race).
            User::withoutEvents(fn () => User::factory()->create());

            try {
                DB::transaction(fn () => User::withoutEvents(fn () => User::factory()->create()));
                $this->fail('The database let an account beyond the limit in.');
            } catch (QueryException $e) {
                $this->assertSame(ProjectUserGuard::SQLSTATE, (string) $e->getCode());
                $this->assertInstanceOf(ProjectLimitReached::class, ProjectUserGuard::translate($e));

                // The refusal of the database is the answer of the limit, not a server error.
                $response = $this->app->make(ExceptionHandler::class)->render(request(), $e);
                $this->assertSame(403, $response->getStatusCode());
                $this->assertStringContainsString('project_limit_reached', (string) $response->getContent());
            }
        });

        $this->assertSame($existing + 1, User::query()->count());

        // The count of the application is taken under the lock of the trigger.
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        try {
            $this->inside($this->a, fn () => User::factory()->create());
            $this->fail('An account beyond the limit was created.');
        } catch (ProjectLimitReached) {
            $locks = array_keys(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock')));
            $counts = array_keys(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, '"users"')));
            $this->assertNotSame([], $locks);
            $this->assertNotSame([], $counts);
            $this->assertLessThan(end($counts), $locks[0], 'locked, then counted');
        }

        // A limit that is raised or lifted reaches the database of the project.
        $this->api('PUT', "/projects/{$this->a->ref}/limits", ['limits' => ['max_users' => $existing + 2]])->assertOk();
        $this->inside($this->a, fn () => User::factory()->create());
        $this->api('PUT', "/projects/{$this->a->ref}/limits", ['limits' => null])->assertOk();
        $this->assertNull(DB::table('_platform.limits')->where('key', 'max_users')->value('value'));
        $this->inside($this->a, fn () => User::factory()->create());
        $this->assertSame($existing + 3, User::query()->count());
    }

    public function test_the_stored_bytes_of_the_usage_are_measured_on_the_disk(): void
    {
        $disk = (string) config('supabase-storage.disk');
        $base = storage_path('framework/testing/projects-'.bin2hex(random_bytes(6)));
        config(['projects.storage_base_root' => $base, "filesystems.disks.{$disk}" => ['driver' => 'local', 'root' => $base.DIRECTORY_SEPARATOR.'objects-disk', 'throw' => true]]);
        Storage::forgetDisk($disk);

        try {
            // Each project has its own root: what A stores is not what B stores.
            $this->inside($this->a, function () use ($disk): void {
                Storage::disk($disk)->put('objects/ab/abcdef', str_repeat('x', 1500));
                Storage::disk($disk)->put('objects/cd/cdefgh', str_repeat('y', 500));
                Storage::disk($disk)->put('elsewhere/not-an-object', str_repeat('z', 9000));
            });

            // No row says so (a row could say anything): the disk is what is measured.
            $this->assertSame(0, DB::table('storage_objects')->count());
            $collector = $this->app->make(ProjectUsageCollector::class);

            $this->assertSame(2000, $collector->measure($this->a, Carbon::now())['storage_bytes']);
            $this->assertSame(0, $collector->measure($this->b, Carbon::now())['storage_bytes']);
        } finally {
            Storage::forgetDisk($disk);
            (new Filesystem)->deleteDirectory($base);
        }
    }
}
