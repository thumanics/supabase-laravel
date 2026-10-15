<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The limiters are attached and never keyed by the IP alone: behind a reverse
 * proxy every visitor may share one address.
 */
class RateLimitingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function member(): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_blocked' => false,
            'otp_enabled' => false,
        ]);
        $user->assignRole('user');

        return $user;
    }

    public function test_the_global_api_limit_is_enforced_per_authenticated_user(): void
    {
        config(['app.api_rate_limit' => 2]);
        Sanctum::actingAs($this->member());

        $this->getJson('/api/notifications')->assertOk();
        $this->getJson('/api/notifications')->assertOk();
        $this->getJson('/api/notifications')->assertStatus(429);
    }

    public function test_anonymous_bootstrap_calls_are_not_globally_throttled(): void
    {
        config(['app.api_rate_limit' => 1]);

        for ($i = 0; $i < 3; $i++) {
            $this->getJson('/api/authenticate')->assertOk();
        }
    }

    public function test_login_throttling_does_not_lock_out_other_accounts(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/login', ['email' => 'attacked@example.test', 'password' => 'wrong']);
        }

        $this->postJson('/api/login', ['email' => 'attacked@example.test', 'password' => 'wrong'])
            ->assertStatus(429);

        for ($i = 0; $i < 31; $i++) {
            $this->assertNotSame(
                429,
                $this->postJson('/api/login', ['email' => "user{$i}@example.test", 'password' => 'wrong'])->status(),
                'failed logins on other accounts must not exhaust a shared per-IP budget'
            );
        }
    }

    public function test_chunk_uploads_do_not_consume_the_global_budget(): void
    {
        config(['app.api_rate_limit' => 1]);
        Sanctum::actingAs($this->member());

        // Validation failures (422) are fine: they only must not be 429.
        for ($i = 0; $i < 3; $i++) {
            $this->assertNotSame(429, $this->postJson('/api/files/upload-chunk', [])->status());
        }
    }
}
