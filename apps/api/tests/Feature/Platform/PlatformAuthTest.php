<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\PlatformApiKey;
use App\Platform\PlatformApiKeys;

class PlatformAuthTest extends PlatformApiTestCase
{
    public function test_outside_the_console_host_it_is_a_404(): void
    {
        $this->registerProject('a', 'a.projects.test');

        $this->api('GET', '/projects', host: 'a.projects.test')->assertNotFound();
        $this->api('GET', '/projects', host: 'nobody.projects.test')->assertNotFound();
    }

    public function test_missing_invalid_revoked_and_expired_keys_are_a_401(): void
    {
        $keys = $this->app->make(PlatformApiKeys::class);

        $this->atHost(self::CONSOLE)->getJson('/platform/v1/projects')->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
        $this->api('GET', '/projects', key: 'sl_plk_'.str_repeat('z', 40))->assertUnauthorized();
        $this->api('GET', '/projects', key: 'whatever')->assertUnauthorized();

        [$revoked, $revokedKey] = $keys->create('revoked');
        $keys->revoke($revoked);
        $this->api('GET', '/projects', key: $revokedKey)->assertUnauthorized();

        [$expired, $expiredKey] = $keys->create('expired');
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->api('GET', '/projects', key: $expiredKey)->assertUnauthorized();

        $this->api('GET', '/projects')->assertOk();
    }

    public function test_personal_and_oauth_tokens_are_refused(): void
    {
        $this->api('GET', '/projects', key: 'sl_pat_'.str_repeat('a', 40))->assertUnauthorized();
        $this->api('GET', '/projects', key: 'sl_oat_'.str_repeat('a', 40))->assertUnauthorized();
    }

    public function test_a_malformed_key_never_reaches_the_database(): void
    {
        $this->api('GET', '/projects', key: 'sl_plk_'.str_repeat(chr(255), 40))->assertUnauthorized();
        $this->api('GET', '/projects', key: 'sl_plk_'.str_repeat('a', 41))->assertUnauthorized();
    }

    public function test_failures_are_limited_per_address_but_never_lock_a_valid_key_out(): void
    {
        config(['projects.api_failure_limit' => 3]);

        foreach (range(1, 3) as $attempt) {
            $this->api('GET', '/projects', key: 'sl_plk_'.str_repeat('z', 40))->assertUnauthorized();
        }
        $this->api('GET', '/projects', key: 'sl_plk_'.str_repeat('z', 40))->assertStatus(429);

        // The same address with the right key is served.
        $this->api('GET', '/projects')->assertOk();
    }

    public function test_a_valid_key_is_limited_per_key(): void
    {
        config(['projects.api_rate_limit' => 2]);

        $this->api('GET', '/projects')->assertOk();
        $this->api('GET', '/projects')->assertOk();
        $this->api('GET', '/projects')->assertStatus(429);
    }

    public function test_a_forwarded_console_host_does_not_open_the_api_on_a_project_host(): void
    {
        $this->registerProject('a', 'a.projects.test');

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->api('GET', '/projects', host: 'a.projects.test', data: [])
            ->assertNotFound();

        $this->atHost('a.projects.test')
            ->withHeaders(['Authorization' => 'Bearer '.$this->key, 'X-Forwarded-Host' => self::CONSOLE])
            ->getJson('/platform/v1/projects')
            ->assertNotFound();
    }

    public function test_a_registry_sharing_the_database_of_the_installation_is_refused(): void
    {
        config(['projects.allow_shared_registry' => false]);

        $this->api('GET', '/projects')->assertStatus(503)->assertJsonPath('code', 'platform_misconfigured');
        $this->artisan('platform:key:create', ['name' => 'x'])->assertFailed();
        $this->artisan('platform:install')->assertFailed();
    }

    public function test_the_key_is_stored_hashed(): void
    {
        $record = PlatformApiKey::query()->where('prefix', substr($this->key, 0, 15))->firstOrFail();

        $this->assertSame(hash('sha256', $this->key), $record->hash);
        $this->assertStringNotContainsString($this->key, json_encode($record->getAttributes(), JSON_THROW_ON_ERROR));

        $this->api('GET', '/projects')->assertOk();
        $this->assertNotNull($record->fresh()?->last_used_at);
    }
}
