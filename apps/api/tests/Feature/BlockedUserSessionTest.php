<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * An account blocked by an admin loses access on its very next request, even
 * though its session / token survived the block.
 */
class BlockedUserSessionTest extends TestCase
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
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole('user');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    public function test_the_factory_never_creates_blocked_accounts_by_chance(): void
    {
        $this->assertSame(0, User::factory()->count(30)->create()->where('is_blocked', true)->count());
        $this->assertTrue(User::factory()->blocked()->create()->isBlocked());
    }

    public function test_user_blocked_after_login_is_refused_on_the_next_requests(): void
    {
        $user = $this->member();
        Sanctum::actingAs($user);

        $this->getJson('/api/user-menus')->assertOk();

        // An admin blocks the account while its session is still alive.
        $user->blockUser();

        foreach (['/api/user-menus', '/api/documents', '/api/notifications', '/api/modules-manifest', '/api/files/user-files'] as $uri) {
            $this->getJson($uri)->assertStatus(403);
        }

        $this->postJson('/api/toggle-otp', ['otp_enabled' => false])->assertStatus(403);
        $this->postJson('/api/send-otp')->assertStatus(403);
    }

    public function test_a_blocked_account_cannot_log_in(): void
    {
        $user = $this->member();
        $user->blockUser();

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertStatus(403)
            ->assertJson(['is_blocked' => true]);
        $this->assertGuest('api');
    }

    public function test_unblocked_user_is_not_affected(): void
    {
        Sanctum::actingAs($this->member());

        $this->getJson('/api/user-menus')->assertOk();
        $this->getJson('/api/notifications')->assertOk();
    }
}
