<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Roles;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Settings › Roles: a role created through the API gets the `api` guard
 * (the column is NOT NULL; the guard used to be dropped, a 500), keeps its
 * display name, and no other guard can be asked for.
 */
class RoleCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin', 'api');
        $admin = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $admin->assignRole('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs($admin);
    }

    public function test_a_role_is_created_with_the_api_guard_and_its_display_name(): void
    {
        $this->postJson('/api/roles', ['name' => 'editor', 'display_name' => 'Éditeur', 'guard_name' => 'api'])->assertCreated();

        $role = Roles::query()->where('name', 'editor')->sole();
        $this->assertSame('api', $role->getAttribute('guard_name'));
        $this->assertSame('Éditeur', $role->display_name);
    }

    public function test_the_guard_defaults_to_api(): void
    {
        $this->postJson('/api/roles', ['name' => 'reviewer'])->assertCreated();

        $this->assertSame('api', Roles::query()->where('name', 'reviewer')->sole()->getAttribute('guard_name'));
    }

    public function test_another_guard_is_refused(): void
    {
        $this->postJson('/api/roles', ['name' => 'intruder', 'guard_name' => 'web'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('guard_name');
    }

    public function test_a_role_is_updated(): void
    {
        $id = $this->postJson('/api/roles', ['name' => 'editor'])->assertCreated()->json('data.id');

        $this->patchJson("/api/roles/{$id}", ['name' => 'editor', 'display_name' => 'Rédacteur en chef'])->assertOk();

        $this->assertSame('Rédacteur en chef', Roles::query()->findOrFail($id)->display_name);
    }
}
