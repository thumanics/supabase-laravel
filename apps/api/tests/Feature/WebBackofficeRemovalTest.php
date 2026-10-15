<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The backend is a pure API: the Blade backoffice that authenticated through
 * the SPA session outside the API pipeline (no OTP gate, no blocked check, no
 * policies) is gone, while self sign-up through the API stays a feature.
 */
class WebBackofficeRemovalTest extends TestCase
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

    public function test_the_blade_backoffice_routes_are_gone(): void
    {
        foreach (['/dashboard', '/profile', '/admin', '/backoffice/users', '/backoffice/roles', '/login', '/register'] as $uri) {
            $this->get($uri)->assertNotFound();
        }
    }

    public function test_a_password_only_session_cannot_delete_its_account_through_the_web(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_blocked' => false,
            'otp_enabled' => true,
            'otp_status_auth' => 0,
        ]);
        $user->assignRole('user');

        $this->actingAs($user, 'api')->delete('/profile', ['password' => 'password'])->assertNotFound();

        $this->assertNotNull($user->fresh());
    }

    public function test_the_root_url_answers_instead_of_a_server_error(): void
    {
        $this->get('/')->assertOk()->assertJsonPath('name', config('app.name'));
    }

    public function test_unauthenticated_non_json_api_request_gets_401_not_500(): void
    {
        $this->get('/api/user-menus')->assertStatus(401);
    }

    public function test_self_sign_up_through_the_api_still_works(): void
    {
        Notification::fake();

        $this->postJson('/api/register', [
            'first_name' => 'Self',
            'last_name' => 'Signup',
            'email' => 'self.signup@example.test',
            'password' => 'Str0ng!Passw0rd',
            'password_confirmation' => 'Str0ng!Passw0rd',
        ])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'self.signup@example.test']);
    }
}
