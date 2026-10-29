<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Models\JobStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Jobs\Support\HistoryProbeJob;
use Tests\Feature\Jobs\Support\TrackedProbeJob;
use Tests\TestCase;
use Throwable;

/**
 * job_statuses is the history of every queued job (App\Listeners\RecordJobHistory
 * on the queue events), not only of the Trackable ones, and /api/admin/jobs
 * serves it to the administrators.
 */
class JobHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin', 'api');
        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_a_plain_job_is_recorded_with_its_queue_attempts_duration_and_payload_summary(): void
    {
        HistoryProbeJob::dispatch()->onQueue('high');

        $row = JobStatus::query()->sole();
        $this->assertSame(HistoryProbeJob::class, $row->type);
        $this->assertSame(JobStatus::STATUS_FINISHED, $row->status);
        $this->assertSame('sync', $row->queue, 'the sync driver reports its own name as the queue');
        $this->assertSame('sync', $row->connection);
        $this->assertSame(1, $row->attempts);
        $this->assertNotNull($row->uuid);
        $this->assertNotNull($row->started_at);
        $this->assertNotNull($row->finished_at);
        $this->assertIsInt($row->duration_ms);
        $this->assertNull($row->error);
        $this->assertSame(HistoryProbeJob::class, $row->payload['class'] ?? null);
        $this->assertSame(2, $row->payload['max_tries'] ?? null);
        $this->assertSame(45, $row->payload['timeout'] ?? null);
        // Tags are added to the payload by Horizon on the redis driver only.
        $this->assertArrayNotHasKey('command', $row->payload, 'the serialized command never reaches the history');
    }

    public function test_a_failing_job_is_recorded_as_failed_with_its_error(): void
    {
        try {
            HistoryProbeJob::dispatch(fail: true);
        } catch (Throwable) {
            // The sync driver rethrows: the history is what matters here.
        }

        $row = JobStatus::query()->sole();
        $this->assertSame(JobStatus::STATUS_FAILED, $row->status);
        $this->assertSame('sync', $row->queue);
        $this->assertStringContainsString('RuntimeException: probe failure', (string) $row->error);
        $this->assertNotNull($row->finished_at);
    }

    public function test_a_trackable_job_keeps_its_single_row_and_its_progress(): void
    {
        TrackedProbeJob::dispatch(steps: 2);

        $row = JobStatus::query()->sole();
        $this->assertSame(TrackedProbeJob::class, $row->type);
        $this->assertSame(JobStatus::STATUS_FINISHED, $row->status);
        $this->assertSame(2, $row->progress_max);
        $this->assertSame(2, $row->progress_now);
        $this->assertSame(['steps' => 2], $row->input);
        $this->assertSame(['done' => 2], $row->output);
        $this->assertNotNull($row->uuid);
        $this->assertIsInt($row->duration_ms);
    }

    public function test_only_an_administrator_lists_and_filters_the_history(): void
    {
        $this->getJson('/api/admin/jobs')->assertStatus(401);

        $member = $this->makeUser('user');
        $admin = $this->makeUser('admin');
        Sanctum::actingAs($member);
        $this->getJson('/api/admin/jobs')->assertStatus(403);

        Carbon::setTestNow('2026-10-23 10:00:00');
        HistoryProbeJob::dispatch()->onQueue('high');
        try {
            HistoryProbeJob::dispatch(fail: true);
        } catch (Throwable) {
        }
        $owned = JobStatus::query()->create(['type' => 'App\\Jobs\\OwnedJob', 'status' => JobStatus::STATUS_QUEUED, 'queue' => 'high', 'connection' => 'redis', 'user_id' => $member->id]);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($admin);

        // Every job is recorded, the ones the account creation queued too:
        // the counts are taken on the probes, not on the whole table.
        $total = JobStatus::query()->count();
        $this->assertGreaterThanOrEqual(3, $total);
        $probes = HistoryProbeJob::class;

        $this->getJson('/api/admin/jobs')->assertOk()
            ->assertJsonCount($total, 'data')
            ->assertJsonFragment(['id' => $owned->id]);
        // The owner's notification of that row is itself a queued job (one more row).
        $this->getJson('/api/admin/jobs?type=OwnedJob')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $owned->id)
            ->assertJsonPath('data.0.user.id', $member->id)
            ->assertJsonPath('data.0.user.email', $member->email);
        $this->getJson('/api/admin/jobs?type=HistoryProbeJob')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', $probes);
        $this->getJson('/api/admin/jobs?type=HistoryProbeJob&status=failed')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'failed');
        $this->getJson('/api/admin/jobs?type=HistoryProbeJob&failed_only=1')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/jobs?type=HistoryProbeJob&status=finished')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/jobs?queue=high')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.queue', 'high');
        $this->getJson('/api/admin/jobs?connection=redis')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/jobs?connection=sync')->assertOk()->assertJsonCount($total - 1, 'data');
        $this->getJson('/api/admin/jobs?type=OwnedJob')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/admin/jobs?user_id={$member->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/jobs?from=2026-10-24')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/jobs?to=2026-10-24')->assertOk()->assertJsonCount($total, 'data');
        $this->getJson('/api/admin/jobs?status=bogus')->assertStatus(422)->assertJsonValidationErrors(['status']);
        $this->getJson('/api/admin/jobs?from=2026-10-24&to=2026-10-23')->assertStatus(422)->assertJsonValidationErrors(['to']);
        $this->getJson('/api/admin/jobs?per_page=500')->assertStatus(422)->assertJsonValidationErrors(['per_page']);

        $this->getJson("/api/admin/jobs/{$owned->id}")->assertOk()
            ->assertJsonPath('data.id', $owned->id)
            ->assertJsonPath('data.user.id', $member->id);
        $this->getJson('/api/admin/jobs/999999')->assertStatus(404);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => false, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }
}
