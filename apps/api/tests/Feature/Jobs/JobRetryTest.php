<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Models\JobStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Jobs\Support\HistoryProbeJob;
use Tests\TestCase;

/**
 * POST /api/admin/jobs/{job}/retry: an administrator pushes a failed job
 * back onto its queue (what `queue:retry {uuid}` does); only a job that is
 * failed AND still in failed_jobs can be retried.
 */
class JobRetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin', 'api');
        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => false, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function failedJob(bool $inFailedJobs = true, string $status = JobStatus::STATUS_FAILED): JobStatus
    {
        $uuid = (string) Str::uuid();

        if ($inFailedJobs) {
            app('queue.failer')->log('sync', 'default', (string) json_encode([
                'uuid' => $uuid,
                'displayName' => HistoryProbeJob::class,
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['commandName' => HistoryProbeJob::class, 'command' => serialize(new HistoryProbeJob)],
                'attempts' => 1,
            ]), new RuntimeException('probe failure'));
        }

        return JobStatus::query()->create([
            'uuid' => $uuid,
            'type' => HistoryProbeJob::class,
            'status' => $status,
            'queue' => 'default',
            'connection' => 'sync',
            'error' => 'RuntimeException: probe failure',
        ]);
    }

    public function test_a_guest_and_a_member_are_refused(): void
    {
        $job = $this->failedJob();

        $this->postJson("/api/admin/jobs/{$job->id}/retry")->assertStatus(401);

        Sanctum::actingAs($this->makeUser('user'));
        $this->postJson("/api/admin/jobs/{$job->id}/retry")->assertStatus(403);

        $this->assertSame(1, DB::table('failed_jobs')->where('uuid', $job->uuid)->count());
    }

    public function test_an_administrator_retries_a_failed_job(): void
    {
        $job = $this->failedJob();
        Sanctum::actingAs($this->makeUser('admin'));

        $this->postJson("/api/admin/jobs/{$job->id}/retry")
            ->assertStatus(202)
            ->assertJsonPath('data.id', $job->id)
            ->assertJsonPath('data.uuid', $job->uuid);

        // queue:retry removes the row it pushed back onto the queue.
        $this->assertSame(0, DB::table('failed_jobs')->where('uuid', $job->uuid)->count());

        // A second click has nothing left to replay.
        $this->postJson("/api/admin/jobs/{$job->id}/retry")->assertStatus(409);
    }

    public function test_only_a_failed_job_still_in_failed_jobs_can_be_retried(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $finished = $this->failedJob(status: JobStatus::STATUS_FINISHED);
        $this->postJson("/api/admin/jobs/{$finished->id}/retry")->assertStatus(409);
        $this->assertSame(1, DB::table('failed_jobs')->where('uuid', $finished->uuid)->count());

        $pruned = $this->failedJob(inFailedJobs: false);
        $this->postJson("/api/admin/jobs/{$pruned->id}/retry")->assertStatus(409);

        $this->postJson('/api/admin/jobs/999999/retry')->assertStatus(404);
    }
}
