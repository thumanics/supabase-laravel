<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The page sizes the front offers (10, 25, 50, 100, and 100 for the menu
 * screen's categories and roles) stay under the cap of the Orion lists, and
 * a page over the cap is refused with the cap in the message, not the size
 * that was asked.
 */
class PaginationLimitTest extends TestCase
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

    public function test_the_page_sizes_of_the_front_are_accepted(): void
    {
        foreach ([10, 25, 50, 100] as $size) {
            $this->getJson("/api/categories?page=1&limit={$size}")->assertOk();
            $this->getJson("/api/roles?page=1&limit={$size}")->assertOk();
        }
    }

    public function test_a_page_over_the_cap_names_the_cap(): void
    {
        $this->getJson('/api/categories?page=1&limit=101')
            ->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '100') && ! str_contains($message, '101'));
    }
}
