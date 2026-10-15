<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A 404 keeps its status and JSON shape (success + message) but never
 * discloses the internal exception message (model class, route path).
 */
class NotFoundResponseTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_route_404_does_not_leak_the_exception_message(): void
    {
        $response = $this->getJson('/api/does-not-exist');

        $response->assertStatus(404)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['success', 'message'])
            ->assertJsonMissingPath('exception');
        $this->assertStringNotContainsString('could not be found', $response->getContent());
    }

    public function test_missing_model_404_does_not_leak_the_model_class(): void
    {
        Role::findOrCreate('admin', 'api');
        $admin = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $admin->assignRole('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/modules/does-not-exist/records');

        $response->assertStatus(404)
            ->assertJsonPath('success', false)
            ->assertJsonMissingPath('exception');
        $this->assertStringNotContainsString('App\\Models', $response->getContent());
        $this->assertStringNotContainsString('No query results for model', $response->getContent());
    }
}
