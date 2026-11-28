<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Studio\PlatformSettings;
use App\Services\Vault\Vault;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Configuration: the registry, what an administrator may read and
 * write, the secrets (encrypted, never returned), how the stored values reach
 * the config, the reset, the rotation of the Prometheus token and the
 * behaviour without the table.
 */
class PlatformSettingsTest extends AuthTestCase
{
    private const URL = '/api/studio/platform-settings';

    private const SECRET = 'sup3r-s3cret-value-9f2c';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    public function test_every_registry_key_points_at_an_existing_config_key(): void
    {
        $registry = PlatformSettings::registry();
        $this->assertGreaterThan(40, count($registry));

        foreach ($registry as $key => $def) {
            $this->assertTrue(config()->has($def['config']), "{$key}: config key {$def['config']} does not exist");
            $this->assertContains($def['group'], PlatformSettings::GROUPS);
            $this->assertContains($def['type'], ['bool', 'int', 'string', 'enum', 'time', 'email', 'url', 'secret']);
            $this->assertContains($def['effect'], [PlatformSettings::EFFECT_REQUEST, PlatformSettings::EFFECT_SCHEDULER, PlatformSettings::EFFECT_RESTART]);
            $this->assertSame('studio_configuration.fields.'.$key, $def['label']);
        }

        $this->assertNotContains('backup_settings_key', array_keys($registry));
        $this->assertNotContains('captcha_enabled', array_keys($registry));
        $this->assertNotContains('captcha_provider', array_keys($registry));
    }

    public function test_only_an_administrator_reads_and_writes(): void
    {
        $this->assertSame(401, $this->send($this->device, 'GET', self::URL)->status());
        $this->assertSame(401, $this->send($this->device, 'PUT', self::URL, ['settings' => ['sql_max_rows' => 10]])->status());

        $this->actAs('user');

        $this->read()->assertForbidden();
        $this->write(['sql_max_rows' => 10])->assertForbidden();
        $this->send($this->device, 'POST', self::URL.'/metrics-token')->assertForbidden();
        $this->assertSame(0, PlatformSetting::query()->count());
    }

    public function test_the_writes_need_a_recent_authentication(): void
    {
        $this->actAs('admin');
        $this->travel(10)->minutes();

        $this->read()->assertOk();
        $this->write(['sql_max_rows' => 10])->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->send($this->device, 'POST', self::URL.'/metrics-token')->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->assertSame(0, PlatformSetting::query()->count());

        $this->send($this->device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->write(['sql_max_rows' => 10])->assertOk();
    }

    public function test_the_screen_lists_the_groups_with_value_default_and_source(): void
    {
        $this->actAs('admin');
        config(['studio.sql.max_rows' => 500]);

        $response = $this->read()->assertOk()->assertJsonStructure(['data' => ['groups' => [['group', 'items']], 'env_only']]);

        $this->assertSame(PlatformSettings::GROUPS, array_column($response->json('data.groups'), 'group'));

        $items = collect($response->json('data.groups'))->pluck('items')->flatten(1)->keyBy('key');
        $this->assertCount(count(PlatformSettings::registry()), $items);

        $rows = $items['sql_max_rows'];
        $this->assertSame(500, $rows['value']);
        $this->assertSame(500, $rows['default']);
        $this->assertSame('default', $rows['source']);
        $this->assertSame('int', $rows['type']);
        $this->assertSame(1, $rows['min']);
        $this->assertSame(10000, $rows['max']);
        $this->assertSame('request', $rows['effect']);
        $this->assertSame('studio_configuration.fields.sql_max_rows', $rows['label']);
        $this->assertSame('restart', $items['graphql_enabled']['effect']);
        $this->assertSame('scheduler', $items['backup_run_at']['effect']);

        $this->write(['sql_max_rows' => 25])->assertOk();

        $rows = collect($this->read()->json('data.groups'))->pluck('items')->flatten(1)->firstWhere('key', 'sql_max_rows');
        $this->assertSame(25, $rows['value']);
        $this->assertSame(500, $rows['default']);
        $this->assertSame('studio', $rows['source']);
    }

    public function test_a_partial_update_is_validated_against_the_registry(): void
    {
        $this->actAs('admin');

        $this->write(['sql_max_rows' => 0])->assertStatus(422)->assertJsonValidationErrors('settings.sql_max_rows');
        $this->write(['sql_max_rows' => 'many'])->assertStatus(422)->assertJsonValidationErrors('settings.sql_max_rows');
        $this->write(['sql_timeout_ms' => 999999])->assertStatus(422)->assertJsonValidationErrors('settings.sql_timeout_ms');
        $this->write(['backup_run_at' => '25:99'])->assertStatus(422)->assertJsonValidationErrors('settings.backup_run_at');
        $this->write(['backup_run_at' => null])->assertStatus(422)->assertJsonValidationErrors('settings.backup_run_at');
        $this->write(['backup_notification_email' => 'not-an-email'])->assertStatus(422)->assertJsonValidationErrors('settings.backup_notification_email');
        $this->write(['sms_gateway_url' => 'ftp://phone.local'])->assertStatus(422)->assertJsonValidationErrors('settings.sms_gateway_url');
        $this->write(['sms_gateway_sim' => 4])->assertStatus(422)->assertJsonValidationErrors('settings.sms_gateway_sim');
        $this->write(['graphql_enabled' => 'maybe'])->assertStatus(422)->assertJsonValidationErrors('settings.graphql_enabled');
        $this->write(['sms_gateway_path' => 'message'])->assertStatus(422)->assertJsonValidationErrors('settings.sms_gateway_path');

        $this->write(['no_such_key' => 1])->assertStatus(422)->assertJsonValidationErrors('settings.no_such_key');
        $this->write(['captcha_enabled' => true])->assertStatus(422)->assertJsonValidationErrors('settings.captcha_enabled');
        $this->write(['backup_settings_key' => 'x'])->assertStatus(422);
        $this->send($this->device, 'PUT', self::URL, ['reset' => ['no_such_key']])->assertStatus(422)->assertJsonValidationErrors('reset.0');
        $this->send($this->device, 'PUT', self::URL, ['clear' => ['sql_max_rows']])->assertStatus(422)->assertJsonValidationErrors('clear.0');
        $this->send($this->device, 'PUT', self::URL, [])->assertStatus(422);

        $this->assertSame(0, PlatformSetting::query()->count());

        $this->write(['sql_max_rows' => 40, 'backup_run_at' => '03:30', 'backup_notification_email' => 'ops@example.com', 'graphql_introspection' => false, 'sms_gateway_sim' => null])->assertOk();

        $this->assertEqualsCanonicalizing(
            ['sql_max_rows', 'backup_run_at', 'backup_notification_email', 'graphql_introspection', 'sms_gateway_sim'],
            PlatformSetting::query()->pluck('key')->all(),
        );
        $this->assertSame(40, config('studio.sql.max_rows'));
        $this->assertSame('03:30', config('backup.schedule.run_at'));
        $this->assertSame('ops@example.com', config('backup.notifications.mail.to'));
        $this->assertFalse(config('graphql.introspection'));
    }

    public function test_a_secret_is_encrypted_at_rest_and_never_returned(): void
    {
        $this->actAs('admin');

        $response = $this->write(['captcha_secret' => self::SECRET, 'sms_gateway_password' => self::SECRET.'-b', 'backup_archive_password' => self::SECRET.'-c'])->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertStringNotContainsString(self::SECRET, $this->read()->getContent());

        $items = collect($this->read()->json('data.groups'))->pluck('items')->flatten(1)->keyBy('key');
        $this->assertTrue($items['captcha_secret']['configured']);
        $this->assertSame('studio', $items['captcha_secret']['source']);
        $this->assertArrayNotHasKey('value', $items['captcha_secret']);
        $this->assertArrayNotHasKey('default', $items['captcha_secret']);

        $raw = (string) PlatformSetting::query()->whereKey('captcha_secret')->value('value');
        $this->assertStringNotContainsString(self::SECRET, $raw);
        $this->assertSame('vault:platform.captcha_secret', $raw);
        $this->assertSame(self::SECRET, app(Vault::class)->get('platform.captcha_secret'));
        $this->assertSame(self::SECRET, config('supabase-auth.captcha.secret'));

        // Empty: the stored secret stays.
        $this->write(['captcha_secret' => '', 'captcha_site_key' => 'site-1'])->assertOk();
        $this->write(['sms_gateway_password' => null])->assertOk();
        $this->assertSame(self::SECRET, config('supabase-auth.captcha.secret'));
        $this->assertSame(self::SECRET.'-b', config('supabase-auth.sms.android_gateway.password'));

        // Explicit clear: removed, and not given back by the .env.
        $this->send($this->device, 'PUT', self::URL, ['clear' => ['captcha_secret']])->assertOk();
        $items = collect($this->read()->json('data.groups'))->pluck('items')->flatten(1)->keyBy('key');
        $this->assertFalse($items['captcha_secret']['configured']);
        $this->assertNull(config('supabase-auth.captcha.secret'));

        // Reset: the .env value comes back.
        $this->send($this->device, 'PUT', self::URL, ['reset' => ['captcha_secret']])->assertOk();
        $this->assertNull(PlatformSetting::query()->whereKey('captcha_secret')->first());
    }

    public function test_the_stored_values_are_applied_to_the_config_of_a_fresh_process(): void
    {
        $this->actAs('admin');
        $this->write(['graphql_max_depth' => 7, 'backup_keep_all_days' => 3, 'metrics_enabled' => false, 'captcha_secret' => self::SECRET, 'sync_push_enabled' => false])->assertOk();

        config([
            'graphql.max_depth' => 15,
            'backup.cleanup.default_strategy.keep_all_backups_for_days' => 7,
            'studio.reports.enabled' => true,
            'supabase-auth.captcha.secret' => null,
            'sync.push.enabled' => true,
        ]);

        $fresh = new PlatformSettings($this->app->make(Config::class), $this->app->make(Cache::class));
        $fresh->apply();

        $this->assertSame(7, config('graphql.max_depth'));
        $this->assertSame(7, config('lighthouse.security.max_query_depth'));
        $this->assertSame(3, config('backup.cleanup.default_strategy.keep_all_backups_for_days'));
        $this->assertFalse(config('studio.reports.enabled'));
        $this->assertSame(self::SECRET, config('supabase-auth.captcha.secret'));
        $this->assertFalse(config('sync.push.enabled'));

        // Only the keys read at boot: a web request applies those before the providers boot.
        config(['graphql.max_depth' => 15, 'sync.push.enabled' => true]);
        (new PlatformSettings($this->app->make(Config::class), $this->app->make(Cache::class)))->apply(restartOnly: true);
        $this->assertSame(15, config('graphql.max_depth'));
        $this->assertFalse(config('sync.push.enabled'));
    }

    public function test_a_request_honours_a_change_made_by_another_process(): void
    {
        $this->actAs('admin');
        config(['studio.sql.max_rows' => 500]);

        PlatformSetting::query()->create(['key' => 'sql_max_rows', 'value' => '77']);
        $this->app->make(Cache::class)->forget(PlatformSettings::CACHE_KEY);

        $rows = collect($this->read()->json('data.groups'))->pluck('items')->flatten(1)->firstWhere('key', 'sql_max_rows');
        $this->assertSame(77, $rows['value']);
        $this->assertSame(500, $rows['default']);
        $this->assertSame(77, config('studio.sql.max_rows'));
    }

    public function test_a_reset_gives_the_env_value_back(): void
    {
        $this->actAs('admin');
        config(['studio.sql.timeout_ms' => 10000, 'cron.retention_days' => 30]);

        $this->write(['sql_timeout_ms' => 2500, 'cron_retention_days' => 5])->assertOk();
        $this->assertSame(2500, config('studio.sql.timeout_ms'));

        $this->send($this->device, 'PUT', self::URL, ['reset' => ['sql_timeout_ms', 'cron_retention_days']])->assertOk();

        $this->assertSame(10000, config('studio.sql.timeout_ms'));
        $this->assertSame(30, config('cron.retention_days'));
        $this->assertSame(0, PlatformSetting::query()->count());
        $items = collect($this->read()->json('data.groups'))->pluck('items')->flatten(1)->keyBy('key');
        $this->assertSame('default', $items['sql_timeout_ms']['source']);
        $this->assertSame(10000, $items['sql_timeout_ms']['value']);
    }

    public function test_the_metrics_token_is_shown_once_and_serves_prometheus(): void
    {
        $admin = $this->actAs('admin');
        config(['studio.reports.token' => 'env-token']);

        $first = $this->send($this->device, 'POST', self::URL.'/metrics-token')->assertOk();
        $token = (string) $first->json('data.token');
        $this->assertSame(48, strlen($token));
        $this->assertStringContainsString('no-store', (string) $first->headers->get('Cache-Control'));

        $this->assertStringNotContainsString($token, $this->read()->getContent());
        $items = collect($this->read()->json('data.groups'))->pluck('items')->flatten(1)->keyBy('key');
        $this->assertTrue($items['metrics_token']['configured']);
        $this->assertSame('studio', $items['metrics_token']['source']);
        $this->assertArrayNotHasKey('value', $items['metrics_token']);

        $raw = (string) PlatformSetting::query()->whereKey('metrics_token')->value('value');
        $this->assertStringNotContainsString($token, $raw);
        $this->assertSame('vault:platform.metrics_token', $raw);
        $this->assertSame($token, app(Vault::class)->get('platform.metrics_token'));
        $this->assertSame($admin->getKey(), (int) PlatformSetting::query()->whereKey('metrics_token')->value('updated_by'));

        $this->assertSame($token, config('studio.reports.token'));
        $this->withHeader('Authorization', 'Bearer env-token')->get('/api/metrics')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer '.$token)->get('/api/metrics')->assertOk();

        $second = (string) $this->send($this->device, 'POST', self::URL.'/metrics-token')->assertOk()->json('data.token');
        $this->assertNotSame($token, $second);
        $this->assertSame($second, config('studio.reports.token'));
    }

    public function test_the_env_only_section_never_exposes_a_secret(): void
    {
        $this->actAs('admin');
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'studio.database.backup_settings_key' => 'backup-key-value-xyz',
            'database.connections.pgsql.password' => 'db-password-xyz',
            'studio.sql.allow_writes' => true,
            'studio.policies.allow_writes' => false,
        ]);

        $response = $this->read()->assertOk();
        $content = $response->getContent();
        $this->assertStringNotContainsString('backup-key-value-xyz', $content);
        $this->assertStringNotContainsString('db-password-xyz', $content);
        $this->assertStringNotContainsString(base64_encode(str_repeat('k', 32)), $content);

        $groups = collect($response->json('data.env_only'))->keyBy('id');
        $this->assertSame(['database', 'keys', 'safety'], $groups->keys()->all());

        $keys = collect($groups['keys']['items'])->keyBy('env');
        $this->assertSame('secret', $keys['APP_KEY']['kind']);
        $this->assertTrue($keys['APP_KEY']['configured']);
        $this->assertNull($keys['APP_KEY']['value']);
        $this->assertTrue($keys['BACKUP_SETTINGS_KEY']['configured']);
        $this->assertNull($keys['BACKUP_SETTINGS_KEY']['value']);

        $safety = collect($groups['safety']['items'])->keyBy('env');
        $this->assertTrue($safety['STUDIO_SQL_WRITES']['value']);
        $this->assertFalse($safety['STUDIO_POLICY_WRITES']['value']);
        $this->assertSame(['STUDIO_SQL_WRITES', 'STUDIO_POLICY_WRITES', 'STUDIO_SCHEMA_WRITES', 'STUDIO_DATABASE_RESTORE', 'STUDIO_CONNECTIONS_ALLOW_SUPERUSER_KILL'], $safety->keys()->all());

        $database = collect($groups['database']['items'])->pluck('env')->all();
        $this->assertContains('DB_HOST', $database);
        $this->assertContains('DB_SSLMODE', $database);
        $this->assertNotContains('DB_PASSWORD', $database);

        // The safety switches are not managed settings.
        foreach (['studio_sql_writes', 'sql_writes', 'policy_writes', 'database_restore', 'allow_superuser_kill'] as $key) {
            $this->write([$key => true])->assertStatus(422);
        }
    }

    public function test_a_change_is_recorded_with_the_keys_and_never_a_secret_value(): void
    {
        $this->actAs('admin');

        $this->write(['sql_max_rows' => 12, 'captcha_secret' => self::SECRET])->assertOk();
        $this->send($this->device, 'PUT', self::URL, ['reset' => ['sql_max_rows'], 'clear' => ['captcha_secret']])->assertOk();
        $this->send($this->device, 'POST', self::URL.'/metrics-token')->assertOk();

        $entries = Activity::query()->where('log_name', 'studio')->orderBy('id')->get();
        $this->assertCount(3, $entries);
        $this->assertSame('platform_settings.updated', $entries[0]->event);
        $this->assertEqualsCanonicalizing(['sql_max_rows', 'captcha_secret'], $entries[0]->properties['keys']);
        $this->assertSame(['sql_max_rows'], $entries[1]->properties['reset']);
        $this->assertSame(['captcha_secret'], $entries[1]->properties['cleared']);
        $this->assertSame('platform_settings.metrics_token_rotated', $entries[2]->event);

        $dump = $entries->toJson();
        $this->assertStringNotContainsString(self::SECRET, $dump);
        $this->assertStringNotContainsString((string) config('studio.reports.token'), $dump);
    }

    public function test_without_the_table_the_defaults_apply_and_nothing_fails(): void
    {
        $this->actAs('admin');
        config(['studio.sql.max_rows' => 500]);
        Schema::drop(PlatformSettings::TABLE);
        $this->app->make(Cache::class)->forget(PlatformSettings::CACHE_KEY);

        $settings = new PlatformSettings($this->app->make(Config::class), $this->app->make(Cache::class));
        $settings->apply();
        $settings->apply(restartOnly: true);

        $this->assertSame([], $settings->overrides());
        $this->assertSame(500, config('studio.sql.max_rows'));

        $rows = collect($this->read()->assertOk()->json('data.groups'))->pluck('items')->flatten(1)->firstWhere('key', 'sql_max_rows');
        $this->assertSame('default', $rows['source']);
        $this->assertSame(500, $rows['value']);
    }

    public function test_an_unreadable_secret_leaves_the_default_in_place(): void
    {
        $this->actAs('admin');
        config(['supabase-auth.captcha.secret' => 'from-env']);
        PlatformSetting::query()->create(['key' => 'captcha_secret', 'value' => 'not-an-encrypted-payload']);
        $this->app->make(Cache::class)->forget(PlatformSettings::CACHE_KEY);

        $this->read()->assertOk();

        $this->assertSame('from-env', config('supabase-auth.captcha.secret'));
    }

    public function test_the_database_screen_reports_the_network_and_tls_state(): void
    {
        $this->actAs('admin');

        $response = $this->send($this->device, 'GET', '/api/studio/database/status')->assertOk()->assertJsonStructure(['data' => ['network' => [
            'server' => ['available', 'reason', 'ssl'],
            'session' => ['available', 'reason', 'ssl', 'version', 'cipher', 'bits'],
            'hba' => ['available', 'reason', 'items'],
            'how' => ['env', 'directory'],
        ]]]);

        $network = $response->json('data.network');
        $this->assertTrue($network['server']['available']);
        $this->assertIsBool($network['server']['ssl']);
        $this->assertTrue($network['session']['available']);
        $this->assertIsBool($network['session']['ssl']);
        $this->assertSame(['POSTGRES_ALLOWED_CIDRS', 'POSTGRES_SSL'], $network['how']['env']);

        if ($network['hba']['available']) {
            foreach ($network['hba']['items'] as $rule) {
                $this->assertSame(['line', 'type', 'database', 'user', 'address', 'method'], array_keys($rule));
            }
        } else {
            $this->assertNotNull($network['hba']['reason']);
            $this->assertSame([], $network['hba']['items']);
        }
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    public function test_the_sms_gateway_address_is_guarded_and_a_new_one_needs_the_password_again(): void
    {
        // The installation allows private networks here (STUDIO_LOG_DRAINS_ALLOW_PRIVATE, off by default).
        config(['studio.log_drains.allow_private_networks' => true]);
        $this->actAs('admin');
        config([
            'supabase-auth.sms.android_gateway.url' => 'http://192.168.1.13:3080',
            'supabase-auth.sms.android_gateway.password' => 'stored-gateway-password',
        ]);

        $this->write(['sms_gateway_url' => 'http://169.254.169.254/latest'])
            ->assertStatus(422)->assertJsonValidationErrors('settings.sms_gateway_url');

        $this->write(['sms_gateway_url' => 'http://192.168.1.50:3080'])
            ->assertStatus(422)->assertJsonValidationErrors('settings.sms_gateway_password');

        // A password that the same request resets or clears is not "typed again".
        $this->send($this->device, 'PUT', self::URL, [
            'settings' => ['sms_gateway_url' => 'http://192.168.1.50:3080', 'sms_gateway_password' => 'typed-again-for-it'],
            'reset' => ['sms_gateway_password'],
        ])->assertStatus(422)->assertJsonValidationErrors('settings.sms_gateway_password');

        $this->write(['sms_gateway_url' => 'http://192.168.1.50:3080', 'sms_gateway_password' => 'typed-again-for-it'])->assertOk();
    }

    public function test_the_env_password_of_the_sms_gateway_never_comes_back_for_another_address(): void
    {
        // The installation allows private networks here (STUDIO_LOG_DRAINS_ALLOW_PRIVATE, off by default).
        config(['studio.log_drains.allow_private_networks' => true]);
        $this->actAs('admin');
        config([
            'supabase-auth.sms.android_gateway.url' => 'http://192.168.1.13:3080',
            'supabase-auth.sms.android_gateway.password' => 'env-gateway-password',
        ]);

        // Two requests: a new address with any password, then the .env password back.
        $this->write(['sms_gateway_url' => 'http://192.168.1.50:3080', 'sms_gateway_password' => 'x'])->assertOk();
        $this->assertSame('x', config('supabase-auth.sms.android_gateway.password'));

        $this->send($this->device, 'PUT', self::URL, ['reset' => ['sms_gateway_password']])
            ->assertStatus(422)->assertJsonValidationErrors('settings.sms_gateway_password');
        $this->send($this->device, 'PUT', self::URL, ['reset' => ['sms_gateway_password'], 'clear' => ['sms_gateway_password']])
            ->assertStatus(422)->assertJsonValidationErrors('settings.sms_gateway_password');
        $this->assertSame('x', config('supabase-auth.sms.android_gateway.password'));
        $this->assertSame('http://192.168.1.50:3080', config('supabase-auth.sms.android_gateway.url'));

        // Together with the address, the .env pair is back.
        $this->send($this->device, 'PUT', self::URL, ['reset' => ['sms_gateway_password', 'sms_gateway_url']])->assertOk();
        $this->assertSame('env-gateway-password', config('supabase-auth.sms.android_gateway.password'));
        $this->assertSame('http://192.168.1.13:3080', config('supabase-auth.sms.android_gateway.url'));
    }

    private function read(): TestResponse
    {
        return $this->send($this->device, 'GET', self::URL);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function write(array $settings): TestResponse
    {
        return $this->send($this->device, 'PUT', self::URL, ['settings' => $settings]);
    }
}
