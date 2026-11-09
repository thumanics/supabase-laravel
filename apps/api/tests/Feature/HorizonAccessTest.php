<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SimpleBackupJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The Horizon dashboard (/horizon, App\Providers\HorizonServiceProvider) is
 * for administrators only, in every environment: no `local` bypass, a
 * blocked administrator is refused too.
 */
class HorizonAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin', 'api');
        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_a_guest_and_a_member_are_refused(): void
    {
        $this->get('/horizon')->assertStatus(403);
        $this->getJson('/horizon/api/stats')->assertStatus(403);

        Sanctum::actingAs($this->makeUser('user'));
        $this->get('/horizon')->assertStatus(403);
        $this->getJson('/horizon/api/stats')->assertStatus(403);
    }

    public function test_a_blocked_administrator_is_refused(): void
    {
        Sanctum::actingAs($this->makeUser('admin', blocked: true));

        $this->get('/horizon')->assertStatus(403);
    }

    public function test_an_administrator_opens_the_dashboard(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->get('/horizon')->assertOk()->assertSee('Horizon');
    }

    public function test_the_supervisors_listen_to_every_queue_family(): void
    {
        $queues = collect(config('horizon.defaults'))->flatMap(fn (array $supervisor): array => $supervisor['queue'])->all();

        foreach (['default', 'high', 'low', config('media-library.queue_name'), SimpleBackupJob::QUEUE] as $queue) {
            $this->assertContains($queue, $queues, "a Horizon supervisor must listen to {$queue}");
        }

        $this->assertSame(['app', 'media', 'backups'], array_keys(config('horizon.environments.production')));
    }

    private function makeUser(string $role, bool $blocked = false): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => $blocked, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }
}
