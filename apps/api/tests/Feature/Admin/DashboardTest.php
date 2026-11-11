<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Actions\Dashboard\ProbeServices;
use App\Models\JobStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * GET /api/admin/dashboard: key figures, sign-ins per day, state of the
 * services and latest activity, for the administrators only.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin', 'api');
        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_a_guest_is_refused(): void
    {
        $this->getJson('/api/admin/dashboard')->assertStatus(401);
    }

    public function test_a_member_is_refused(): void
    {
        Sanctum::actingAs($this->makeUser('user'));

        $this->getJson('/api/admin/dashboard')->assertStatus(403);
    }

    public function test_an_administrator_gets_the_figures_the_daily_series_and_the_services(): void
    {
        Carbon::setTestNow('2026-10-23 10:00:00');
        $admin = $this->makeUser('admin');
        Sanctum::actingAs($admin);

        activity()->event('login')->causedBy($admin)->log('logged in');
        activity()->event('login')->causedBy($admin)->log('logged in');
        $this->loginAt($admin, '2026-10-21 08:00:00');
        $this->loginAt($admin, '2026-10-01 08:00:00');
        $this->loginAt($admin, '2026-09-01 08:00:00');
        JobStatus::query()->create(['type' => 'App\\Jobs\\Recent', 'status' => JobStatus::STATUS_FAILED]);
        JobStatus::query()->create(['type' => 'App\\Jobs\\Fine', 'status' => JobStatus::STATUS_FINISHED]);
        $old = JobStatus::query()->create(['type' => 'App\\Jobs\\Old', 'status' => JobStatus::STATUS_FAILED]);
        $old->forceFill(['created_at' => '2026-10-01 08:00:00'])->save();

        $response = $this->getJson('/api/admin/dashboard')->assertOk()
            ->assertJsonStructure(['data' => [
                'days',
                'stats' => ['users', 'exposed_tables', 'buckets', 'objects', 'failed_jobs'],
                'logins' => [['date', 'count']],
                'services' => [['key', 'status', 'detail']],
                'recent_activity' => [['id', 'event', 'description', 'subject', 'causer', 'created_at']],
            ]])
            ->assertJsonPath('data.days', 7)
            ->assertJsonPath('data.stats.users', User::query()->count())
            ->assertJsonPath('data.stats.failed_jobs', 1)
            ->assertJsonCount(7, 'data.logins')
            ->assertJsonPath('data.logins.0', ['date' => '2026-10-17', 'count' => 0])
            ->assertJsonPath('data.logins.4', ['date' => '2026-10-21', 'count' => 1])
            ->assertJsonPath('data.logins.6', ['date' => '2026-10-23', 'count' => 2]);

        $this->assertSame(
            ['database', 'storage', 'realtime', 'queue', 'mail'],
            array_column($response->json('data.services'), 'key'),
        );
        $this->assertSame('ok', $response->json('data.services.0.status'));
        $this->assertStringStartsWith('PostgreSQL', (string) $response->json('data.services.0.detail'));
        $this->assertIsInt($response->json('data.stats.exposed_tables'));

        $month = $this->getJson('/api/admin/dashboard?days=30')->assertOk()
            ->assertJsonPath('data.days', 30)
            ->assertJsonCount(30, 'data.logins');
        $this->assertSame(4, array_sum(array_column($month->json('data.logins'), 'count')));

        $this->getJson('/api/admin/dashboard?days=12')->assertStatus(422);
    }

    public function test_a_failing_probe_is_reported_down_and_never_breaks_the_response(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->app->bind(ProbeServices::class, fn (): ProbeServices => new class extends ProbeServices
        {
            protected function database(): array
            {
                throw new RuntimeException('connection refused');
            }

            protected function reachable(string $host, int $port): bool
            {
                return false;
            }
        });
        config([
            'mail.default' => 'smtp',
            'queue.connections.probe' => ['driver' => 'redis', 'connection' => 'default'],
        ]);
        // The request itself must keep running on the sync queue.
        config(['queue.default' => 'probe']);

        $services = collect($this->getJson('/api/admin/dashboard')->assertOk()->json('data.services'))
            ->pluck('status', 'key');

        $this->assertSame('down', $services['database']);
        $this->assertSame('down', $services['queue']);
        $this->assertSame('down', $services['mail']);
        $this->assertSame('disabled', $services['realtime']);
    }

    private function loginAt(User $user, string $at): void
    {
        $activity = activity()->event('login')->causedBy($user)->log('logged in');
        Activity::query()->whereKey($activity?->getKey())->update(['created_at' => $at]);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => false, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }
}
