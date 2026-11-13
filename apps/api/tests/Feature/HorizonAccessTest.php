<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessSendEmailToAllUsers;
use App\Jobs\SimpleBackupJob;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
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

        $expected = [
            'default', 'high', 'low',
            config('queue.names.mail'), config('queue.names.notifications'), config('queue.names.files'),
            config('media-library.queue_name'), config('webhooks.delivery.queue'), config('cron.queue'),
            config('vector.queue.queue'), SimpleBackupJob::QUEUE,
        ];

        foreach ($expected as $queue) {
            $this->assertContains($queue, $queues, "a Horizon supervisor must listen to {$queue}");
        }

        foreach (['production', 'local'] as $environment) {
            $this->assertEqualsCanonicalizing(
                array_keys(config('horizon.defaults')),
                array_keys(config("horizon.environments.{$environment}")),
                "every supervisor must be started in {$environment}",
            );
        }
    }

    public function test_the_queued_work_goes_to_its_own_queue(): void
    {
        $this->assertSame(config('queue.names.mail'), (new ProcessSendEmailToAllUsers)->queue);
        $this->assertSame(
            ['mail' => 'mail', 'database' => 'notifications', 'broadcast' => 'notifications'],
            (new VerifyEmailNotification)->viaQueues(),
        );
        $this->assertSame('cron', config('cron.queue'));
    }

    private function makeUser(string $role, bool $blocked = false): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => $blocked, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }
}
