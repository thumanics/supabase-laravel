<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * /api/roles/count and /api/permissions/count feed the admin dashboard only.
 */
class RolePermissionCountAuthorizationTest extends TestCase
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

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    public function test_a_member_cannot_read_role_and_permission_counts(): void
    {
        Sanctum::actingAs($this->makeUser('user'));

        $this->getJson('/api/roles/count')->assertStatus(403);
        $this->getJson('/api/permissions/count')->assertStatus(403);
    }

    public function test_an_admin_reads_role_and_permission_counts(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->getJson('/api/roles/count')->assertOk()->assertJsonPath('count', 2);
        $this->getJson('/api/permissions/count')->assertOk()->assertJsonStructure(['count']);
    }

    public function test_anonymous_cannot_read_counts(): void
    {
        $this->getJson('/api/roles/count')->assertStatus(401);
        $this->getJson('/api/permissions/count')->assertStatus(401);
    }
}
