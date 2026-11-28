<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\PlatformSetting;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Modules de la plateforme: the audience of a brick (all, admins, off).
 * `admins` cuts a brick for the users while an administrator fixes it: 404 for
 * the others, the schedule and the data untouched.
 */
class PlatformFeatureStatesTest extends AuthTestCase
{
    private const URL = '/api/studio/features';

    /** @var array<string, mixed> */
    private array $admin = ['jar' => []];

    /** @var array<string, mixed> */
    private array $user = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->admin = $this->browserLogin($this->makeUser('admin'));
        $this->user = $this->browserLogin($this->makeUser('user'));
    }

    private function setState(string $key, string $state, bool $cascade = false): TestResponse
    {
        return $this->send($this->admin, 'PUT', self::URL.'/'.$key, ['state' => $state, 'cascade' => $cascade]);
    }

    private function state(string $key): string
    {
        Cache::flush();

        return app(PlatformFeatures::class)->state($key);
    }

    public function test_a_user_facing_brick_in_admins_is_404_for_a_user_and_open_for_an_administrator(): void
    {
        $probes = ['graphql' => ['POST', '/graphql/v1'], 'storage' => ['GET', '/storage/v1/bucket'], 'sync' => ['GET', '/sync/v1/pull']];

        foreach ($probes as $key => [$method, $uri]) {
            $this->assertNotSame(404, $this->send($this->user, $method, $uri)->status(), $key.' all: user');

            $this->setState($key, 'admins', cascade: true)->assertOk()->assertJsonPath('data.features.'.$this->index($key).'.state', 'admins');

            $this->assertSame(404, $this->send($this->user, $method, $uri)->status(), $key.' admins: user');
            $this->assertNotSame(404, $this->send($this->admin, $method, $uri)->status(), $key.' admins: admin');

            $this->setState($key, 'off', cascade: true)->assertOk();
            $this->assertSame(404, $this->send($this->user, $method, $uri)->status(), $key.' off: user');
            $this->assertSame(404, $this->send($this->admin, $method, $uri)->status(), $key.' off: admin');

            $this->setState($key, 'all', cascade: true)->assertOk();
            $this->assertNotSame(404, $this->send($this->user, $method, $uri)->status(), $key.' all again');
        }
    }

    public function test_an_administrator_brick_offers_admins_and_off_and_its_all_is_admins(): void
    {
        $features = collect($this->send($this->admin, 'GET', self::URL)->assertOk()->json('data.features'))->keyBy('key');

        $this->assertSame(['admins', 'off'], $features['webhooks']['states']);
        $this->assertSame(['all', 'admins', 'off'], $features['storage']['states']);
        $this->assertSame('admins', $features['webhooks']['state']);
        $this->assertSame('all', $features['storage']['state']);

        $this->setState('webhooks', 'all')->assertOk();
        $this->assertSame('admins', $this->state('webhooks'));
        $this->assertSame(403, $this->send($this->user, 'GET', '/api/webhooks')->status(), 'the role middleware still refuses a user');
        $this->assertNotSame(404, $this->send($this->admin, 'GET', '/api/webhooks')->status());

        $this->setState('webhooks', 'maybe')->assertStatus(422);
    }

    public function test_the_rows_written_before_the_states_are_still_read(): void
    {
        foreach (['chat' => 'true', 'storage' => 'false', 'webhooks' => 'true', 'cron' => 'false', 'realtime' => 'true', 'sync' => '"admins"'] as $key => $raw) {
            PlatformSetting::query()->create(['key' => 'feature_'.$key, 'value' => $raw]);
        }

        $this->assertSame('all', $this->state('chat'));
        $this->assertSame('off', $this->state('storage'));
        $this->assertSame('admins', $this->state('webhooks'), 'true on an administrator brick');
        $this->assertSame('off', $this->state('cron'));
        $this->assertSame('all', $this->state('realtime'));
        $this->assertSame('admins', $this->state('sync'));
        $this->assertSame('all', $this->state('vector') === 'admins' ? 'all' : 'x', 'no row: the open state');
    }

    public function test_a_brick_that_shares_a_configuration_setting_is_off_exactly_when_the_setting_is(): void
    {
        $this->setState('graphql', 'admins')->assertOk();
        $this->assertSame('admins', $this->state('graphql'));
        $this->assertSame('true', DB::table('platform_settings')->where('key', 'graphql_enabled')->value('value'));

        $this->setState('graphql', 'off')->assertOk();
        $this->assertSame('false', DB::table('platform_settings')->where('key', 'graphql_enabled')->value('value'));
        $this->assertSame(0, DB::table('platform_settings')->where('key', 'feature_graphql')->count(), 'no second source of truth');

        $this->send($this->admin, 'PUT', '/api/studio/platform-settings', ['settings' => ['graphql_enabled' => true]])->assertOk();
        $this->assertSame('all', $this->state('graphql'));

        $this->setState('graphql', 'admins')->assertOk();
        $this->send($this->admin, 'PUT', '/api/studio/platform-settings', ['settings' => ['graphql_enabled' => false]])->assertOk();
        $this->assertSame('off', $this->state('graphql'), 'the Configuration screen cuts it');
    }

    public function test_a_brick_is_never_more_open_than_what_it_needs(): void
    {
        $this->setState('realtime', 'admins')->assertStatus(422)
            ->assertJsonPath('code', 'feature_has_dependents')
            ->assertJsonPath('features', ['chat']);
        $this->assertSame('all', $this->state('realtime'));

        $this->setState('metrics', 'off')->assertStatus(422)->assertJsonPath('features', ['alerts']);

        $response = $this->setState('realtime', 'admins', cascade: true)->assertOk();
        $this->assertEqualsCanonicalizing(['realtime', 'chat'], $response->json('data.changed'));
        $this->assertSame('admins', $this->state('chat'));
        $this->assertSame('all', $this->state('storage'));

        $this->setState('chat', 'all')->assertStatus(422)
            ->assertJsonPath('code', 'feature_requires_disabled')
            ->assertJsonPath('features', ['realtime']);

        $this->setState('chat', 'all', cascade: true)->assertOk();
        $this->assertSame('all', $this->state('realtime'));

        $this->setState('metrics', 'admins')->assertOk();
        $this->assertSame('admins', $this->state('alerts'), 'alerts is admins by nature');
    }

    public function test_the_menus_of_a_brick_in_admins_are_hidden_from_the_users_only(): void
    {
        $categoryId = DB::table('categories')->insertGetId(['name' => 'General', 'slug' => 'general', 'created_at' => now(), 'updated_at' => now()]);

        foreach (['chat' => ['admin', 'user'], 'studio-storage' => ['admin'], 'dashboard' => ['admin', 'user']] as $slug => $roles) {
            DB::table('menus')->insert([
                'name' => $slug, 'slug' => $slug, 'icon' => 'x', 'color' => '#000', 'route' => '/index/'.$slug,
                'roles' => json_encode($roles), 'disable' => 1, 'category_id' => $categoryId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $slugs = fn (array &$device): array => collect($this->send($device, 'GET', '/api/user-menus')->assertOk()->json('data'))->pluck('slug')->sort()->values()->all();

        $this->assertSame(['chat', 'dashboard'], $slugs($this->user));

        $this->setState('chat', 'admins')->assertOk();
        $this->assertSame(['dashboard'], $slugs($this->user));
        $this->assertSame(['chat', 'dashboard', 'studio-storage'], $slugs($this->admin));

        $this->setState('chat', 'off')->assertOk();
        $this->assertSame(['dashboard'], $slugs($this->user));
        $this->assertSame(['dashboard', 'studio-storage'], $slugs($this->admin));
    }

    public function test_the_public_settings_list_what_the_caller_may_use_and_only_admins_see_the_states(): void
    {
        $guest = ['jar' => []];
        $this->setState('storage', 'admins', cascade: true)->assertOk();
        $this->setState('graphql', 'off')->assertOk();

        $guestSettings = $this->send($guest, 'GET', '/api/settings')->assertOk();
        $userSettings = $this->send($this->user, 'GET', '/api/settings')->assertOk();
        $adminSettings = $this->send($this->admin, 'GET', '/api/settings')->assertOk();

        foreach ([$guestSettings, $userSettings] as $response) {
            $this->assertNotContains('storage', $response->json('features'));
            $this->assertNotContains('chat', $response->json('features'), 'cascaded to admins');
            $this->assertNotContains('graphql', $response->json('features'));
            $this->assertContains('realtime', $response->json('features'));
            $this->assertNull($response->json('feature_states'));
        }

        $features = $adminSettings->json('features');
        $this->assertContains('storage', $features);
        $this->assertContains('chat', $features);
        $this->assertContains('webhooks', $features);
        $this->assertNotContains('graphql', $features);
        $this->assertSame('admins', $adminSettings->json('feature_states.storage'));
        $this->assertSame('off', $adminSettings->json('feature_states.graphql'));
        $this->assertSame('all', $adminSettings->json('feature_states.realtime'));
    }

    public function test_the_scheduler_keeps_running_a_brick_in_admins_and_stops_it_when_off(): void
    {
        $due = function (string $command): bool {
            foreach (app(Schedule::class)->events() as $event) {
                if (str_contains((string) $event->command, $command)) {
                    return $event->filtersPass($this->app);
                }
            }

            $this->fail($command.' is not scheduled');
        };

        foreach (['storage' => 'storage:prune-orphans', 'sync' => 'sync:prune', 'webhooks' => 'webhooks:prune'] as $key => $command) {
            $this->setState($key, 'admins', cascade: true)->assertOk();
            $this->assertTrue($due($command), $command.' runs in admins');

            $this->setState($key, 'off', cascade: true)->assertOk();
            $this->assertFalse($due($command), $command.' stops when off');
        }
    }

    public function test_the_realtime_authorisation_is_refused_to_a_user_when_the_brick_is_in_admins(): void
    {
        $this->setState('realtime', 'admins', cascade: true)->assertOk();

        foreach (['/api/broadcasting/auth', '/api/broadcasting/phoenix'] as $uri) {
            $this->assertSame(404, $this->send($this->user, 'POST', $uri, ['channel_name' => 'private-x', 'socket_id' => '1.2'])->status(), $uri.' user');
            $this->assertNotSame(404, $this->send($this->admin, 'POST', $uri, ['channel_name' => 'private-x', 'socket_id' => '1.2'])->status(), $uri.' admin');
        }
    }

    public function test_a_prometheus_scrape_is_not_cut_by_admins(): void
    {
        config(['studio.reports.token' => 'a-scrape-token-of-the-tests']);
        $this->setState('metrics', 'admins')->assertOk();
        $guest = ['jar' => []];

        $this->assertNotSame(404, $this->send($guest, 'GET', '/api/metrics')->status());

        $this->setState('metrics', 'off', cascade: true)->assertOk();
        $this->assertSame(404, $this->send($guest, 'GET', '/api/metrics')->status());
    }

    public function test_the_legacy_enabled_flag_still_works_and_a_change_records_both_states(): void
    {
        $this->send($this->admin, 'PUT', self::URL.'/sync', ['enabled' => false])->assertOk();
        $this->assertSame('off', $this->state('sync'));
        $this->send($this->admin, 'PUT', self::URL.'/sync', ['enabled' => true])->assertOk();
        $this->assertSame('all', $this->state('sync'));

        $this->setState('sync', 'admins')->assertOk();

        $activity = Activity::query()->where('log_name', 'studio')->where('event', 'platform_features.updated')->latest('id')->firstOrFail();
        $this->assertSame('sync', $activity->getExtraProperty('feature'));
        $this->assertSame('all', $activity->getExtraProperty('old_state'));
        $this->assertSame('admins', $activity->getExtraProperty('new_state'));
    }

    public function test_the_role_preview_says_when_a_brick_is_reserved_to_the_administrators_for_now(): void
    {
        $this->setState('storage', 'admins', cascade: true)->assertOk();

        $preview = fn (string $role): array => collect($this->send($this->admin, 'GET', self::URL.'/preview?role='.$role)->assertOk()->json('data.bricks'))->keyBy('key')->all();

        $user = $preview('user');
        $this->assertSame('admins_only_now', $user['storage']['reason']);
        $this->assertFalse($user['storage']['reachable']);
        $this->assertSame('admins', $user['storage']['state']);
        $this->assertSame('admin_only', $user['webhooks']['reason']);

        $admin = $preview('admin');
        $this->assertNull($admin['storage']['reason']);
        $this->assertTrue($admin['storage']['reachable']);
    }

    private function index(string $key): int
    {
        return (int) array_search($key, array_keys(PlatformFeatures::catalogue()), true);
    }
}
