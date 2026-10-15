<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Regression tests for the 2026-09-04 security audit (VULN-001/002/003/006).
 * They pin the contract, not the implementation: a low-privilege account must
 * never reach admin data or escalate, and credential endpoints must be
 * throttled.
 */
class AuthorizationHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
    }

    /**
     * The factory randomises `is_blocked`; pin every account the tests rely on
     * to an active, verified, OTP-free state so the assertions stay deterministic.
     */
    private function activeUser(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'otp_enabled' => false,
            'is_blocked' => false,
        ]);
    }

    private function member(): User
    {
        $user = $this->activeUser();
        $user->assignRole('user');

        return $user;
    }

    private function admin(): User
    {
        $user = $this->activeUser();
        $user->assignRole('admin');

        return $user;
    }

    public function test_user_listing_endpoints_require_authentication(): void
    {
        foreach (['/api/users/actifs', '/api/users/representants', '/api/users/bloques', '/api/users/stats'] as $uri) {
            $this->getJson($uri)->assertStatus(401);
        }
    }

    public function test_settings_cannot_be_written_anonymously(): void
    {
        $this->postJson('/api/settings', ['site_name' => 'Owned'])->assertStatus(401);
    }

    public function test_member_cannot_read_admin_user_listings(): void
    {
        Sanctum::actingAs($this->member());

        $this->getJson('/api/users/actifs')->assertStatus(403);
        $this->getJson('/api/users')->assertStatus(403);
    }

    public function test_member_cannot_promote_themselves_to_admin(): void
    {
        $member = $this->member();
        Sanctum::actingAs($member);

        $this->patchJson("/api/users/{$member->slug}", [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'roles' => ['admin'],
            'is_blocked' => true,
        ])->assertSuccessful();

        $member->refresh();
        $this->assertFalse($member->hasRole('admin'));
        $this->assertFalse((bool) $member->is_blocked);
    }

    public function test_member_cannot_update_or_delete_another_user(): void
    {
        $victim = $this->member();
        Sanctum::actingAs($this->member());

        $this->patchJson("/api/users/{$victim->slug}", [
            'first_name' => 'x',
            'last_name' => 'y',
            'email' => $victim->email,
        ])->assertStatus(403);

        $this->deleteJson("/api/users/{$victim->slug}")->assertStatus(403);
        $this->postJson("/api/users/{$victim->slug}/block")->assertStatus(403);
    }

    public function test_member_cannot_mutate_roles_or_permissions(): void
    {
        Sanctum::actingAs($this->member());

        $this->postJson('/api/roles', ['name' => 'superadmin'])->assertStatus(403);

        $adminRole = Role::where('name', 'admin')->first();
        $this->deleteJson("/api/roles/{$adminRole->id}")->assertStatus(403);
    }

    public function test_admin_can_grant_roles(): void
    {
        $member = $this->member();
        Sanctum::actingAs($this->admin());

        $this->patchJson("/api/users/{$member->slug}", [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'roles' => ['admin'],
        ])->assertSuccessful();

        $this->assertTrue($member->refresh()->hasRole('admin'));
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $response = $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'wrong']);
            $this->assertNotSame(429, $response->status(), "attempt {$i} must not be throttled yet");
        }

        $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'wrong'])
            ->assertStatus(429);
    }
}
