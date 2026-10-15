<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * No low-privilege route may serialise user records through an Orion include:
 * countries are reference data readable by every account.
 */
class UserDirectoryExposureTest extends TestCase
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

    private function makeUser(string $role, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'email_verified_at' => now(),
            'is_blocked' => false,
            'otp_enabled' => false,
        ], $attributes));
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function countryWithAdmin(): Country
    {
        $country = Country::create([
            'country_code' => 'SN',
            'country_name' => 'Senegal',
            'image_url' => 'https://flags.example/sn.png',
            'dial_code' => '+221',
        ]);
        $admin = $this->makeUser('admin', ['email' => 'admin.secret@example.test']);
        $admin->forceFill(['country_id' => $country->id])->save();

        return $country;
    }

    public function test_country_index_cannot_include_users(): void
    {
        $this->countryWithAdmin();
        Sanctum::actingAs($this->makeUser('user'));

        $response = $this->getJson('/api/countries?include=users');

        $this->assertNotSame(500, $response->status());
        $this->assertStringNotContainsString('admin.secret@example.test', $response->getContent());
        $this->assertNull($response->json('data.0.users'));
    }

    public function test_country_search_cannot_include_users(): void
    {
        $this->countryWithAdmin();
        Sanctum::actingAs($this->makeUser('user'));

        $response = $this->postJson('/api/countries/search', ['includes' => [['relation' => 'users']]]);

        $this->assertNotSame(500, $response->status());
        $this->assertStringNotContainsString('admin.secret@example.test', $response->getContent());
    }

    public function test_country_show_cannot_include_users(): void
    {
        $country = $this->countryWithAdmin();
        Sanctum::actingAs($this->makeUser('user'));

        $response = $this->getJson("/api/countries/{$country->id}?include=users");

        $this->assertStringNotContainsString('admin.secret@example.test', $response->getContent());
    }
}
