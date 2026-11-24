<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\User;
use App\Services\Studio\Alerts\AlertEvaluator;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Modules de la plateforme: the bricks an administrator turns on or
 * off. Off means a 404 on the routes of the brick (no restart), the menu
 * entries gone from /api/user-menus, the scheduled commands skipped, the
 * front told through /api/settings; on again gives everything back.
 */
class PlatformFeaturesTest extends AuthTestCase
{
    private const URL = '/api/studio/features';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
     */
    public static function bricks(): array
    {
        return [
            'graphql' => ['graphql', 'POST', '/graphql/v1', false],
            'realtime' => ['realtime', 'POST', '/realtime/v1/broadcast', false],
            'storage' => ['storage', 'GET', '/storage/v1/bucket', false],
            'vector' => ['vector', 'GET', '/vector/v1/admin/status', false],
            'cron' => ['cron', 'GET', '/api/cron/jobs', false],
            'webhooks' => ['webhooks', 'GET', '/api/webhooks', false],
            'chat' => ['chat', 'GET', '/api/chat/channels', false],
            'sync' => ['sync', 'GET', '/sync/v1/pull', false],
            'log_drains' => ['log_drains', 'GET', '/api/studio/log-drains', true],
            'metrics' => ['metrics', 'GET', '/api/studio/reports', true],
            'alerts' => ['alerts', 'GET', '/api/studio/alerts', true],
        ];
    }

    #[DataProvider('bricks')]
    public function test_a_brick_that_is_off_answers_404_and_comes_back_when_on(string $key, string $method, string $uri, bool $admin): void
    {
        $this->actAs('admin');

        $probe = fn (): int => $admin
            ? $this->send($this->device, $method, $uri)->status()
            : $this->json($method, $uri)->status();

        $this->assertNotSame(404, $probe(), 'on by default');

        $this->toggle($key, false, cascade: true)->assertOk()->assertJsonPath('data.features.'.$this->index($key).'.enabled', false);
        $this->assertSame(404, $probe(), 'off');

        $this->toggle($key, true, cascade: true)->assertOk();
        $this->assertNotSame(404, $probe(), 'on again');
    }

    public function test_the_screen_lists_every_brick_with_its_state_and_its_ties(): void
    {
        $this->actAs('admin');

        $features = collect($this->send($this->device, 'GET', self::URL)->assertOk()->json('data.features'))->keyBy('key');

        foreach (array_keys(PlatformFeatures::catalogue()) as $key) {
            $this->assertSame('brick', $features[$key]['kind']);
            // The AI assistant sends the schema to a provider: off until an administrator turns it on.
            $this->assertSame($key !== 'ai_assistant', $features[$key]['enabled'], $key.' default state');
        }
        $this->assertSame('ai', $features['ai_assistant']['settings_tab'], 'no screen of its own: its tab of the configuration');
        $this->assertNull($features['chat']['settings_tab']);
        $this->assertSame(['realtime', 'storage'], $features['chat']['requires']);
        $this->assertSame(['metrics'], $features['alerts']['requires']);
        $this->assertSame(['realtime'], $features['sync']['soft']);
        $this->assertContains('chat', $features['realtime']['dependents']);
        $this->assertSame('/index/chat', $features['chat']['route']);

        foreach (['rest', 'auth', 'rls', 'studio'] as $core) {
            $this->assertSame('core', $features[$core]['kind']);
        }
        foreach (['sms_signin', 'passkeys', 'sso'] as $auth) {
            $this->assertSame('auth', $features[$auth]['kind']);
            $this->assertSame(PlatformFeatures::AUTH_SCREEN, $features[$auth]['link']);
        }
    }

    public function test_only_an_administrator_uses_the_screen(): void
    {
        $this->assertSame(401, $this->send($this->device, 'GET', self::URL)->status());

        $this->actAs('user');

        $this->send($this->device, 'GET', self::URL)->assertForbidden();
        $this->toggle('graphql', false)->assertForbidden();
    }

    public function test_a_write_needs_a_recent_authentication(): void
    {
        $user = $this->makeUser('admin');
        $this->device = $this->browserLogin($user);

        $this->travel(10)->minutes();
        $this->send($this->device, 'GET', self::URL)->assertOk();

        $this->toggle('graphql', false)->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->assertTrue(app(PlatformFeatures::class)->enabled('graphql'));

        $this->send($this->device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->toggle('graphql', false)->assertOk();
    }

    public function test_turning_off_a_brick_that_others_need_is_refused_and_lists_them(): void
    {
        $this->actAs('admin');

        $this->toggle('realtime', false)->assertStatus(422)
            ->assertJsonPath('code', 'feature_has_dependents')
            ->assertJsonPath('features', ['chat']);
        $this->toggle('metrics', false)->assertStatus(422)->assertJsonPath('features', ['alerts']);
        $this->toggle('storage', false)->assertStatus(422)->assertJsonPath('features', ['chat']);

        $features = app(PlatformFeatures::class);
        $this->assertTrue($features->enabled('realtime') && $features->enabled('chat') && $features->enabled('metrics'));
    }

    public function test_the_cascade_flag_turns_the_dependents_off_too(): void
    {
        $this->actAs('admin');

        $response = $this->toggle('realtime', false, cascade: true)->assertOk();

        $this->assertEqualsCanonicalizing(['realtime', 'chat'], $response->json('data.changed'));
        $features = app(PlatformFeatures::class);
        $this->assertFalse($features->enabled('chat'));
        $this->assertTrue($features->enabled('sync'), 'a soft dependency is never switched');
    }

    public function test_turning_on_a_brick_whose_requirement_is_off_is_refused_unless_cascaded(): void
    {
        $this->actAs('admin');
        $this->toggle('realtime', false, cascade: true)->assertOk();

        $this->toggle('chat', true)->assertStatus(422)
            ->assertJsonPath('code', 'feature_requires_disabled')
            ->assertJsonPath('features', ['realtime']);

        $this->toggle('chat', true, cascade: true)->assertOk();
        $features = app(PlatformFeatures::class);
        $this->assertTrue($features->enabled('realtime') && $features->enabled('chat'));
    }

    public function test_a_soft_dependency_does_not_block(): void
    {
        $this->actAs('admin');
        $this->toggle('chat', false)->assertOk();

        $this->toggle('realtime', false)->assertOk();

        $this->assertTrue(app(PlatformFeatures::class)->enabled('sync'));
    }

    public function test_the_authentication_switches_and_the_core_are_shown_but_not_switchable_here(): void
    {
        $this->actAs('admin');
        app(AuthSettings::class)->update([AuthSettings::SMS_ENABLED => true]);

        $features = collect($this->send($this->device, 'GET', self::URL)->json('data.features'))->keyBy('key');
        $this->assertTrue($features['sms_signin']['enabled']);

        foreach (['sms_signin', 'passkeys', 'sso', 'rest', 'auth', 'rls', 'studio'] as $key) {
            $this->toggle($key, false)->assertStatus(422)->assertJsonPath('code', 'feature_not_switchable');
        }
        $this->toggle('nothing', false)->assertNotFound();

        $this->assertTrue(app(AuthSettings::class)->get(AuthSettings::SMS_ENABLED), 'the switch of Authentication is untouched');
        $this->assertSame(0, DB::table('platform_settings')->where('key', 'like', 'feature_%sms%')->count());
    }

    public function test_graphql_sync_metrics_and_alerts_share_their_switch_with_the_configuration_screen(): void
    {
        $this->actAs('admin');

        $this->toggle('graphql', false)->assertOk();

        $groups = collect($this->send($this->device, 'GET', '/api/studio/platform-settings')->assertOk()->json('data.groups'));
        $item = $groups->firstWhere('group', 'graphql')['items'];
        $this->assertFalse(collect($item)->firstWhere('key', 'graphql_enabled')['value']);
        $this->assertSame(0, DB::table('platform_settings')->where('key', 'feature_graphql')->count(), 'no second row');

        $this->send($this->device, 'PUT', '/api/studio/platform-settings', ['settings' => ['graphql_enabled' => true]])->assertOk();
        $this->assertTrue(app(PlatformFeatures::class)->enabled('graphql'));
    }

    public function test_the_ai_assistant_is_switched_on_and_off_from_the_screen(): void
    {
        $this->actAs('admin');

        // What the screen sends: the audience, not a boolean.
        $this->send($this->device, 'PUT', self::URL.'/ai_assistant', ['state' => PlatformFeatures::ADMINS, 'cascade' => false])->assertOk();
        $features = collect($this->send($this->device, 'GET', self::URL)->assertOk()->json('data.features'))->keyBy('key');
        $this->assertTrue($features['ai_assistant']['enabled'], 'on after the switch');
        $this->assertSame(PlatformFeatures::ADMINS, $features['ai_assistant']['state']);

        $this->toggle('ai_assistant', false)->assertOk();
        $features = collect($this->send($this->device, 'GET', self::URL)->assertOk()->json('data.features'))->keyBy('key');
        $this->assertFalse($features['ai_assistant']['enabled'], 'off after the switch');
    }

    public function test_the_menu_entries_of_a_brick_leave_the_sidebar_and_come_back(): void
    {
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Exploitation', 'slug' => 'exploitation', 'created_at' => now(), 'updated_at' => now()]);

        foreach (['chat' => '/index/chat', 'studio-realtime' => '/index/studio/realtime', 'studio-storage' => '/index/studio/storage', 'studio-alerts' => '/index/studio/alerts', 'studio-sso' => '/index/studio/sso'] as $slug => $route) {
            DB::table('menus')->insert([
                'name' => $slug, 'slug' => $slug, 'icon' => 'x', 'color' => '#000', 'route' => $route,
                'roles' => json_encode(['admin']), 'disable' => 1, 'category_id' => $categoryId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->actAs('admin');
        $slugs = fn (): array => collect($this->send($this->device, 'GET', '/api/user-menus')->assertOk()->json('data'))->pluck('slug')->all();

        $this->assertEqualsCanonicalizing(['chat', 'studio-realtime', 'studio-storage', 'studio-alerts', 'studio-sso'], $slugs());

        $this->toggle('realtime', false, cascade: true)->assertOk();
        $this->assertEqualsCanonicalizing(['studio-storage', 'studio-alerts', 'studio-sso'], $slugs());
        $this->send($this->device, 'GET', '/api/user-menus')->assertJsonPath('meta.total', 3);

        $this->toggle('storage', false)->assertOk();
        $this->toggle('alerts', false)->assertOk();
        $this->assertSame(['studio-sso'], $slugs(), 'an authentication switch never hides its menu');

        $this->toggle('realtime', true)->assertOk();
        $this->toggle('alerts', true)->assertOk();
        $this->assertEqualsCanonicalizing(['studio-realtime', 'studio-alerts', 'studio-sso'], $slugs());

        $this->assertSame(5, DB::table('menus')->count(), 'the menu rows are never deleted');
    }

    public function test_the_public_settings_list_the_bricks_that_are_on(): void
    {
        $guest = ['jar' => []];
        $features = fn (): array => $this->send($guest, 'GET', '/api/settings')->assertOk()->json('features');

        $userFacing = array_keys(array_filter(PlatformFeatures::catalogue(), fn (array $def): bool => ! $def['admin_only']));
        $this->assertEqualsCanonicalizing($userFacing, $features(), 'an administrator screen is not a visitor brick');

        $this->actAs('admin');
        $this->toggle('webhooks', false)->assertOk();
        $this->toggle('graphql', false)->assertOk();

        $list = $features();
        $this->assertNotContains('webhooks', $list);
        $this->assertNotContains('graphql', $list);
        $this->assertContains('chat', $list);
    }

    public function test_a_command_of_a_brick_that_is_off_is_skipped_by_the_scheduler(): void
    {
        $this->actAs('admin');

        $due = function (string $command): bool {
            foreach (app(Schedule::class)->events() as $event) {
                if (str_contains((string) $event->command, $command)) {
                    return $event->filtersPass($this->app);
                }
            }

            $this->fail($command.' is not scheduled');
        };
        $commands = ['storage' => 'storage:prune-orphans', 'cron' => 'cron:prune', 'webhooks' => 'webhooks:prune', 'sync' => 'sync:prune', 'metrics' => 'studio:metrics-flush', 'log_drains' => 'logs:drain'];

        foreach ($commands as $key => $command) {
            $this->assertTrue($due($command), $command.' runs while '.$key.' is on');
            $this->toggle($key, false, cascade: true)->assertOk();
            $this->assertFalse($due($command), $command.' skipped while '.$key.' is off');
            $this->toggle($key, true, cascade: true)->assertOk();
            $this->assertTrue($due($command), $command.' back');
        }
    }

    public function test_the_alert_command_does_nothing_while_alerts_are_off(): void
    {
        $this->actAs('admin');
        $this->toggle('alerts', false)->assertOk();

        $this->mock(AlertEvaluator::class, fn ($mock) => $mock->shouldNotReceive('run'));

        $this->artisan('alerts:evaluate')->assertSuccessful();
    }

    public function test_a_change_is_recorded_and_the_data_stays(): void
    {
        $admin = $this->actAs('admin');
        $this->toggle('webhooks', false)->assertOk();

        $activity = Activity::query()->where('log_name', 'studio')->where('event', 'platform_features.updated')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $activity->causer_id);
        $this->assertSame('webhooks', $activity->getExtraProperty('feature'));
        $this->assertFalse($activity->getExtraProperty('enabled'));

        $this->assertSame('"off"', DB::table('platform_settings')->where('key', 'feature_webhooks')->value('value'));
        $this->assertSame('webhooks', $activity->getExtraProperty('changes') ? array_key_first($activity->getExtraProperty('changes')) : null);
        $this->assertSame('admins', $activity->getExtraProperty('old_state'));
        $this->assertSame('off', $activity->getExtraProperty('new_state'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('webhooks'), 'the tables of a brick stay');
    }

    public function test_the_validation_requires_a_boolean(): void
    {
        $this->actAs('admin');

        $this->send($this->device, 'PUT', self::URL.'/graphql', [])->assertStatus(422);
        $this->send($this->device, 'PUT', self::URL.'/graphql', ['enabled' => 'maybe'])->assertStatus(422);
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    private function toggle(string $key, bool $enabled, bool $cascade = false): TestResponse
    {
        return $this->send($this->device, 'PUT', self::URL.'/'.$key, ['enabled' => $enabled, 'cascade' => $cascade]);
    }

    private function index(string $key): int
    {
        return (int) array_search($key, array_keys(PlatformFeatures::catalogue()), true);
    }
}
