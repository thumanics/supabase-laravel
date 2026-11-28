<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\PlatformSetting;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Services\Studio\LogDrains\DestinationGuard;
use App\Services\Studio\LogDrains\UnsafeDestination;
use App\Services\Studio\PlatformSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Registry mode: the administrator of a hosted project is a tenant, yet the
 * settings of its project were all applied, including the ones that say
 * where the SERVER may connect (private networks for the log drains and the
 * SMS gateway, the address of the SMS gateway, the address of the AI
 * provider). Those keys are reserved to the installation: in a hosted
 * project an override is neither applied nor accepted.
 */
class ReservedPlatformSettingsTest extends AuthTestCase
{
    private const URL = '/api/studio/platform-settings';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'studio.log_drains.allow_private_networks' => false,
            'supabase-auth.sms.android_gateway.url' => 'https://sms.platform.example',
            'studio.ai.base_url' => null,
            'studio.sql.max_rows' => 500,
        ]);
    }

    public function test_the_reserved_keys_are_the_ones_that_widen_what_the_server_reaches(): void
    {
        $this->assertSame(['log_drains_allow_private', 'sms_gateway_url', 'ai_base_url'], PlatformSettings::RESERVED);

        foreach (PlatformSettings::RESERVED as $key) {
            $this->assertArrayHasKey($key, PlatformSettings::registry());
        }

        // Every address an administrator types in this screen is reserved.
        $urls = array_keys(array_filter(PlatformSettings::registry(), fn (array $def): bool => $def['type'] === 'url'));
        $this->assertSame([], array_diff($urls, PlatformSettings::RESERVED));

        $this->assertSame([], app(PlatformSettings::class)->reservedKeys(), 'nothing is reserved in the installation');
    }

    public function test_an_override_stored_in_a_hosted_project_is_not_applied(): void
    {
        $this->storeTenantOverrides();
        config(['projects.reserved_settings' => true]);

        app(PlatformSettings::class)->apply();

        $this->assertFalse(config('studio.log_drains.allow_private_networks'));
        $this->assertSame('https://sms.platform.example', config('supabase-auth.sms.android_gateway.url'));
        $this->assertNull(config('studio.ai.base_url'));
        // The other settings of the project are its own.
        $this->assertSame(25, config('studio.sql.max_rows'));

        // What the switch protects: the metadata service and the private networks stay out of reach.
        $this->expectException(UnsafeDestination::class);
        app(DestinationGuard::class)->check('http://10.0.0.5:9000/ingest');
    }

    public function test_the_installation_keeps_its_own_overrides(): void
    {
        $this->storeTenantOverrides();

        app(PlatformSettings::class)->apply();

        $this->assertTrue(config('studio.log_drains.allow_private_networks'));
        $this->assertSame('http://10.0.0.5:8080', config('supabase-auth.sms.android_gateway.url'));
        $this->assertSame('http://10.0.0.6:11434', config('studio.ai.base_url'));
    }

    public function test_an_override_applied_before_the_project_was_entered_is_taken_back(): void
    {
        $this->storeTenantOverrides();
        $settings = app(PlatformSettings::class);

        $settings->apply();
        $this->assertTrue(config('studio.log_drains.allow_private_networks'));

        config(['projects.reserved_settings' => true]);
        $settings->apply();

        $this->assertFalse(config('studio.log_drains.allow_private_networks'));
        $this->assertSame('https://sms.platform.example', config('supabase-auth.sms.android_gateway.url'));
        $this->assertNull(config('studio.ai.base_url'));
    }

    public function test_a_hosted_project_cannot_write_reset_or_see_them_as_editable(): void
    {
        $this->device = $this->browserLogin($this->makeUser('admin'));
        config(['projects.reserved_settings' => true]);

        $this->write(['settings' => ['log_drains_allow_private' => true]])->assertStatus(422)->assertJsonValidationErrors('settings.log_drains_allow_private');
        $this->write(['settings' => ['sms_gateway_url' => 'https://sms.tenant.example']])->assertStatus(422)->assertJsonValidationErrors('settings.sms_gateway_url');
        $this->write(['settings' => ['ai_base_url' => 'https://ai.tenant.example/v1']])->assertStatus(422)->assertJsonValidationErrors('settings.ai_base_url');
        $this->write(['reset' => ['log_drains_allow_private']])->assertStatus(422)->assertJsonValidationErrors('reset');
        // Refused as a whole: the other key of the request is not stored either.
        $this->write(['settings' => ['sql_max_rows' => 30, 'log_drains_allow_private' => true]])->assertStatus(422);
        $this->assertSame(0, PlatformSetting::query()->count());

        // The service itself drops them, whoever calls it.
        app(PlatformSettings::class)->update(['log_drains_allow_private' => true, 'sql_max_rows' => 40]);
        $this->assertSame(['sql_max_rows'], PlatformSetting::query()->pluck('key')->all());
        $this->assertFalse(config('studio.log_drains.allow_private_networks'));

        $items = collect($this->send($this->device, 'GET', self::URL)->assertOk()->json('data.groups'))->pluck('items')->flatten(1)->keyBy('key');

        foreach (PlatformSettings::RESERVED as $key) {
            $this->assertTrue($items[$key]['locked'], $key);
            $this->assertSame('default', $items[$key]['source'], $key);
        }

        $this->assertFalse($items['sql_max_rows']['locked']);
        $this->assertFalse($items['log_drains_allow_private']['value']);
    }

    public function test_the_installation_writes_them_and_sees_them_editable(): void
    {
        $this->device = $this->browserLogin($this->makeUser('admin'));

        $this->write(['settings' => ['log_drains_allow_private' => true]])->assertOk();
        $this->assertTrue(config('studio.log_drains.allow_private_networks'));

        $items = collect($this->send($this->device, 'GET', self::URL)->json('data.groups'))->pluck('items')->flatten(1)->keyBy('key');
        $this->assertFalse($items['log_drains_allow_private']['locked']);
        $this->assertSame('studio', $items['log_drains_allow_private']['source']);
    }

    public function test_entering_a_hosted_project_reserves_the_keys_and_the_installation_does_not(): void
    {
        config(['projects.mode' => 'registry']);
        $context = app(ProjectContext::class);
        $base = $context->base();
        $rows = ['log_drains_allow_private' => 'true', 'sms_gateway_url' => '"http:\/\/10.0.0.5:8080"', 'ai_base_url' => '"http:\/\/10.0.0.6:11434"', 'sql_max_rows' => '25'];

        $hosted = new Project(
            id: 2,
            ref: str_repeat('b', 20),
            name: 'Project B',
            status: Project::STATUS_ACTIVE,
            dbHost: $base->dbHost,
            dbPort: $base->dbPort,
            dbName: $base->dbName,
            dbUsername: $base->dbUsername,
            dbPassword: $base->dbPassword,
            dbReadHost: null,
            storageRoot: null,
            cachePrefix: null,
            issuer: null,
            corsOrigins: [],
            statefulDomains: [],
            domains: ['b.projects.test'],
        );

        $seen = $context->run($hosted, function () use ($rows): array {
            // What every request of the project does (ApplyPlatformSettings), with what the tenant stored.
            Cache::put(PlatformSettings::CACHE_KEY, $rows, 60);
            app(PlatformSettings::class)->apply();

            return [config('projects.reserved_settings'), config('studio.log_drains.allow_private_networks'), config('supabase-auth.sms.android_gateway.url'), config('studio.ai.base_url'), config('studio.sql.max_rows')];
        });

        $this->assertSame([true, false, 'https://sms.platform.example', null, 25], $seen);
        $this->assertNotTrue(config('projects.reserved_settings'), 'restored when the project is left');

        $seen = $context->run($base, function () use ($rows): array {
            Cache::put(PlatformSettings::CACHE_KEY, $rows, 60);
            app(PlatformSettings::class)->apply();

            return [config('projects.reserved_settings'), config('studio.log_drains.allow_private_networks'), config('supabase-auth.sms.android_gateway.url')];
        });

        $this->assertSame([false, true, 'http://10.0.0.5:8080'], $seen);
    }

    public function test_private_networks_are_closed_unless_the_installation_opens_them(): void
    {
        // What config/studio.php gives when the .env says nothing.
        $saved = [$_ENV['STUDIO_LOG_DRAINS_ALLOW_PRIVATE'] ?? null, $_SERVER['STUDIO_LOG_DRAINS_ALLOW_PRIVATE'] ?? null, getenv('STUDIO_LOG_DRAINS_ALLOW_PRIVATE')];
        unset($_ENV['STUDIO_LOG_DRAINS_ALLOW_PRIVATE'], $_SERVER['STUDIO_LOG_DRAINS_ALLOW_PRIVATE']);
        putenv('STUDIO_LOG_DRAINS_ALLOW_PRIVATE');

        try {
            $shipped = require config_path('studio.php');
        } finally {
            if ($saved[0] !== null) {
                $_ENV['STUDIO_LOG_DRAINS_ALLOW_PRIVATE'] = $saved[0];
            }
            if ($saved[1] !== null) {
                $_SERVER['STUDIO_LOG_DRAINS_ALLOW_PRIVATE'] = $saved[1];
            }
            if ($saved[2] !== false) {
                putenv('STUDIO_LOG_DRAINS_ALLOW_PRIVATE='.$saved[2]);
            }
        }

        $this->assertFalse($shipped['log_drains']['allow_private_networks']);

        // And the guard itself, when the key is missing altogether.
        $drains = (array) config('studio.log_drains');
        unset($drains['allow_private_networks']);
        config(['studio.log_drains' => $drains]);

        try {
            app(DestinationGuard::class)->check('http://10.0.0.5:9000/ingest');
            $this->fail('A private address was accepted.');
        } catch (UnsafeDestination $e) {
            $this->assertSame('private', $e->reason);
        }
    }

    private function storeTenantOverrides(): void
    {
        foreach ([
            'log_drains_allow_private' => true,
            'sms_gateway_url' => 'http://10.0.0.5:8080',
            'ai_base_url' => 'http://10.0.0.6:11434',
            'sql_max_rows' => 25,
        ] as $key => $value) {
            PlatformSetting::query()->create(['key' => $key, 'value' => (string) json_encode($value)]);
        }

        app(PlatformSettings::class)->flush();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function write(array $body): TestResponse
    {
        return $this->send($this->device, 'PUT', self::URL, $body);
    }
}
