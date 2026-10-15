<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Users: block / unblock / toggle-block answer with the right message and a
 * blocked user loses its API tokens.
 */
class UserBlockingTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> */
    protected array $headers = ['Accept-Language' => 'fr'];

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
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_blocked' => false,
            'otp_enabled' => false,
        ]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    public function test_an_admin_can_block_then_unblock_a_user_with_the_right_messages(): void
    {
        Notification::fake();
        Queue::fake();

        $target = $this->makeUser('user');
        $target->createToken('session');

        Sanctum::actingAs($this->makeUser('admin'));

        $this->postJson("/api/users/{$target->slug}/block", [], $this->headers)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', __('user.blocked'))
            ->assertJsonPath('data.message', __('user.blocked'))
            ->assertJsonPath('data.data.is_blocked', true);
        $this->assertTrue((bool) $target->fresh()->is_blocked);
        $this->assertSame(0, $target->tokens()->count(), 'a blocked user loses its tokens');

        $unblock = $this->postJson("/api/users/{$target->slug}/unblock", [], $this->headers);
        $unblock->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', __('user.unblocked'))
            ->assertJsonPath('data.message', __('user.unblocked'))
            ->assertJsonPath('data.data.is_blocked', false);
        $this->assertNotSame(__('user.created'), $unblock->json('data.message'));
        $this->assertFalse((bool) $target->fresh()->is_blocked);
    }

    public function test_toggle_block_switches_the_status_and_reports_it(): void
    {
        Notification::fake();
        Queue::fake();

        $target = $this->makeUser('user');
        $target->createToken('session');

        Sanctum::actingAs($this->makeUser('admin'));

        $this->postJson("/api/users/{$target->slug}/toggle-block", [], $this->headers)
            ->assertOk()
            ->assertJsonPath('message', __('user.blocked'))
            ->assertJsonPath('data.message', __('user.blocked'))
            ->assertJsonPath('data.data.is_blocked', true);
        $this->assertSame(0, $target->tokens()->count(), 'blocking through the toggle revokes tokens too');

        $this->postJson("/api/users/{$target->slug}/toggle-block", [], $this->headers)
            ->assertOk()
            ->assertJsonPath('message', __('user.unblocked'))
            ->assertJsonPath('data.message', __('user.unblocked'))
            ->assertJsonPath('data.data.is_blocked', false);
    }
}
