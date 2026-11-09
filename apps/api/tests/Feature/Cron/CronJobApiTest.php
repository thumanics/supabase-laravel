<?php

declare(strict_types=1);

namespace Tests\Feature\Cron;

use Illuminate\Support\Carbon;
use SupabaseLaravel\Cron\Contracts\AdminResolver;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Models\CronJobRun;

/**
 * /api/cron/jobs: the administration of the scheduled jobs (Supabase Cron
 * equivalent, https://supabase.com/docs/guides/cron): administrators only,
 * cron expression validated, allow list enforced, run history served.
 */
class CronJobApiTest extends CronTestCase
{
    public function test_a_guest_and_a_member_are_refused(): void
    {
        $job = $this->cronJob();

        $this->getJson('/api/cron/jobs')->assertStatus(401);

        $this->actAs($this->member);
        $this->getJson('/api/cron/jobs')->assertStatus(403)->assertJsonPath('error', 'forbidden');
        $this->getJson("/api/cron/jobs/{$job->id}")->assertStatus(403);
        $this->postJson('/api/cron/jobs', ['name' => 'x', 'schedule' => '* * * * *', 'type' => 'command', 'target' => 'cron:prune'])->assertStatus(403);
        $this->putJson("/api/cron/jobs/{$job->id}", ['active' => false])->assertStatus(403);
        $this->deleteJson("/api/cron/jobs/{$job->id}")->assertStatus(403);
        $this->postJson("/api/cron/jobs/{$job->id}/run")->assertStatus(403);
        $this->getJson("/api/cron/jobs/{$job->id}/runs")->assertStatus(403);
        $this->getJson('/api/cron/allow-list')->assertStatus(403);

        $this->assertDatabaseCount('cron_jobs', 1);
        $this->assertTrue($job->refresh()->active);
    }

    public function test_an_administrator_creates_a_job_with_its_next_run(): void
    {
        Carbon::setTestNow('2026-10-23 10:15:00');
        $this->actAs($this->admin);

        $response = $this->postJson('/api/cron/jobs', [
            'name' => 'nightly-prune',
            'description' => 'Drop the old runs',
            'schedule' => '30 2 * * *',
            'timezone' => 'Europe/Paris',
            'type' => 'command',
            'target' => 'cron:prune',
            'arguments' => ['--days' => 14],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'nightly-prune')
            ->assertJsonPath('data.type', 'command')
            ->assertJsonPath('data.target', 'cron:prune')
            ->assertJsonPath('data.arguments.--days', 14)
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.created_by', $this->admin->id)
            ->assertJsonPath('data.last_run_at', null);

        // 02:30 Europe/Paris (CEST, UTC+2) = 00:30 UTC the next day.
        $this->assertSame('2026-10-24T00:30:00+00:00', $response->json('data.next_run_at'));
        $this->assertDatabaseHas('cron_jobs', ['name' => 'nightly-prune', 'created_by' => $this->admin->id]);
    }

    public function test_the_cron_expression_and_the_fields_are_validated(): void
    {
        $this->actAs($this->admin);
        $base = ['name' => 'valid-name', 'type' => 'command', 'target' => 'cron:prune'];

        foreach (['* * * *', '60 * * * *', 'every day', '', '* * * * * * *'] as $expression) {
            $this->postJson('/api/cron/jobs', array_merge($base, ['schedule' => $expression]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['schedule']);
        }

        foreach (['@daily', '@hourly', '*/5 * * * *', '0 0 1 * *', '0 9 * * 1-5'] as $expression) {
            $this->postJson('/api/cron/jobs', array_merge($base, ['schedule' => $expression, 'name' => 'job-'.md5($expression)]))->assertCreated();
        }

        $this->postJson('/api/cron/jobs', array_merge($base, ['schedule' => '* * * * *', 'name' => 'bad name!']))
            ->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->postJson('/api/cron/jobs', array_merge($base, ['schedule' => '* * * * *', 'timezone' => 'Mars/Olympus']))
            ->assertStatus(422)->assertJsonValidationErrors(['timezone']);
        $this->postJson('/api/cron/jobs', array_merge($base, ['schedule' => '* * * * *', 'type' => 'sql']))
            ->assertStatus(422)->assertJsonValidationErrors(['type']);
        $this->postJson('/api/cron/jobs', array_merge($base, ['schedule' => '* * * * *', 'arguments' => ['--days' => ['nested' => 1]]]))
            ->assertStatus(422)->assertJsonValidationErrors(['arguments.--days']);
        $this->postJson('/api/cron/jobs', array_merge($base, ['schedule' => '* * * * *', 'arguments' => ['rm -rf' => 1]]))
            ->assertStatus(422)->assertJsonValidationErrors(['arguments.rm -rf']);
        $this->postJson('/api/cron/jobs', ['schedule' => '* * * * *'])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'type', 'target']);

        // Names are unique.
        $this->cronJob(['name' => 'taken']);
        $this->postJson('/api/cron/jobs', array_merge($base, ['schedule' => '* * * * *', 'name' => 'taken']))
            ->assertStatus(422)->assertJsonValidationErrors(['name']);
    }

    public function test_only_the_allow_list_can_be_scheduled(): void
    {
        $this->actAs($this->admin);
        config(['cron.allowed_jobs' => [Support\RecordingJob::class]]);

        $this->getJson('/api/cron/allow-list')->assertOk()
            ->assertJsonFragment(['commands' => config('cron.allowed_commands')])
            ->assertJsonPath('jobs.0', Support\RecordingJob::class);

        foreach (['migrate:fresh', 'db:wipe', 'tinker', 'app:init', 'queue:work'] as $command) {
            $this->postJson('/api/cron/jobs', ['name' => 'c', 'schedule' => '* * * * *', 'type' => 'command', 'target' => $command])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['target']);
        }

        $this->postJson('/api/cron/jobs', ['name' => 'j', 'schedule' => '* * * * *', 'type' => 'job', 'target' => 'App\\Jobs\\SimpleBackupJob'])
            ->assertStatus(422)->assertJsonValidationErrors(['target']);
        // A command name is not a job and a job class is not a command.
        $this->postJson('/api/cron/jobs', ['name' => 'j', 'schedule' => '* * * * *', 'type' => 'job', 'target' => 'cron:prune'])
            ->assertStatus(422)->assertJsonValidationErrors(['target']);
        $this->postJson('/api/cron/jobs', ['name' => 'j', 'schedule' => '* * * * *', 'type' => 'command', 'target' => Support\RecordingJob::class])
            ->assertStatus(422)->assertJsonValidationErrors(['target']);

        $this->postJson('/api/cron/jobs', ['name' => 'j', 'schedule' => '* * * * *', 'type' => 'job', 'target' => '\\'.Support\RecordingJob::class])
            ->assertCreated()->assertJsonPath('data.target', Support\RecordingJob::class);

        // Changing the type on update cannot smuggle a target past the list.
        $job = $this->cronJob(['name' => 'cmd', 'target' => 'cron:prune']);
        $this->putJson("/api/cron/jobs/{$job->id}", ['type' => 'job'])
            ->assertStatus(422)->assertJsonValidationErrors(['target']);
        $this->assertSame('command', $job->refresh()->type);

        $this->assertDatabaseCount('cron_jobs', 2);
    }

    public function test_an_administrator_updates_lists_and_deletes_jobs(): void
    {
        Carbon::setTestNow('2026-10-23 10:00:00');
        $this->actAs($this->admin);
        $job = $this->cronJob(['name' => 'first', 'last_status' => CronJobRun::STATUS_FAILED]);
        $other = $this->cronJob(['name' => 'second', 'active' => false]);

        $this->putJson("/api/cron/jobs/{$job->id}", ['schedule' => '*/10 * * * *', 'active' => false, 'arguments' => []])
            ->assertOk()
            ->assertJsonPath('data.schedule', '*/10 * * * *')
            ->assertJsonPath('data.active', false)
            ->assertJsonPath('data.next_run_at', null)
            ->assertJsonPath('data.arguments', []);

        $this->patchJson("/api/cron/jobs/{$job->id}", ['active' => true])
            ->assertOk()
            ->assertJsonPath('data.next_run_at', '2026-10-23T10:10:00+00:00');

        $this->getJson('/api/cron/jobs')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'first')->assertJsonPath('data.1.name', 'second');
        $this->getJson('/api/cron/jobs?active=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $other->id);
        $this->getJson('/api/cron/jobs?last_status=failed')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $job->id);
        $this->getJson('/api/cron/jobs?search=sec')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $other->id);
        $this->getJson('/api/cron/jobs?last_status=bogus')->assertStatus(422);
        $this->getJson("/api/cron/jobs/{$job->id}")->assertOk()->assertJsonPath('data.id', $job->id);
        $this->getJson('/api/cron/jobs/999999')->assertStatus(404);

        $this->deleteJson("/api/cron/jobs/{$other->id}")->assertOk();
        $this->assertDatabaseMissing('cron_jobs', ['id' => $other->id]);
        $this->assertDatabaseCount('cron_jobs', 1);
    }

    public function test_run_now_records_a_manual_run_and_its_history_is_served(): void
    {
        Carbon::setTestNow('2026-10-23 10:00:00');
        $this->actAs($this->admin);
        $job = $this->cronJob(['active' => false]);

        $this->postJson("/api/cron/jobs/{$job->id}/run")
            ->assertStatus(202)
            ->assertJsonPath('data.last_status', CronJobRun::STATUS_SUCCEEDED)
            ->assertJsonPath('data.last_run_at', '2026-10-23T10:00:00+00:00');

        $run = CronJobRun::query()->sole();
        $this->assertSame($job->id, $run->cron_job_id);
        $this->assertSame(CronJobRun::TRIGGER_MANUAL, $run->trigger);
        $this->assertSame(0, $run->exit_code);
        $this->assertStringContainsString('older than 7 day(s) deleted', (string) $run->output);
        $this->assertNull($run->error);

        $this->getJson("/api/cron/jobs/{$job->id}/runs")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'succeeded')
            ->assertJsonPath('data.0.trigger', 'manual');
        $this->getJson("/api/cron/jobs/{$job->id}/runs?status=failed")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/cron/jobs/{$job->id}/runs?from=2026-10-24")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/cron/jobs/{$job->id}/runs?to=2026-10-24")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_run_now_is_refused_when_the_package_is_disabled(): void
    {
        $this->actAs($this->admin);
        $job = $this->cronJob();
        config(['cron.enabled' => false]);

        $this->postJson("/api/cron/jobs/{$job->id}/run")->assertStatus(409)->assertJsonPath('error', 'disabled');
        $this->assertDatabaseCount('cron_job_runs', 0);
    }

    public function test_a_job_class_from_the_allow_list_runs_with_its_arguments(): void
    {
        $this->actAs($this->admin);
        config(['cron.allowed_jobs' => [Support\RecordingJob::class]]);
        Support\RecordingJob::$runs = [];
        $job = $this->cronJob(['type' => CronJob::TYPE_JOB, 'target' => Support\RecordingJob::class, 'arguments' => ['label' => 'from-cron', 'count' => 2]]);

        $this->postJson("/api/cron/jobs/{$job->id}/run")->assertStatus(202)->assertJsonPath('data.last_status', 'succeeded');

        $this->assertSame([['from-cron', 2]], Support\RecordingJob::$runs);
    }

    public function test_the_arguments_of_a_row_are_validated_again_at_execution(): void
    {
        // Written by hand (SQL), after the API checks: a nested value never reaches the job constructor.
        $this->actAs($this->admin);
        config(['cron.allowed_jobs' => [Support\RecordingJob::class]]);
        Support\RecordingJob::$runs = [];
        $job = $this->cronJob(['type' => CronJob::TYPE_JOB, 'target' => Support\RecordingJob::class, 'arguments' => ['label' => ['nested' => 'x'], 'bad name' => 1]]);

        $this->postJson("/api/cron/jobs/{$job->id}/run")->assertStatus(202)->assertJsonPath('data.last_status', CronJobRun::STATUS_FAILED);

        $this->assertSame([], Support\RecordingJob::$runs);
        $run = CronJobRun::query()->sole();
        $this->assertSame(CronJobRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('Invalid arguments', (string) $run->error);
        $this->assertStringContainsString('"label" must be a scalar or a list of scalars', (string) $run->error);
        $this->assertStringContainsString('"bad name" is invalid', (string) $run->error);
    }

    /**
     * The routes carry the account gates of the admin group of routes/api.php
     * (user.is.blocked, verified, otp.verified): an administrator who is
     * blocked, whose e-mail is not verified or whose second factor is still
     * pending schedules nothing.
     */
    public function test_a_blocked_an_unverified_and_an_otp_pending_administrator_are_refused(): void
    {
        $job = $this->cronJob();
        $body = ['name' => 'x', 'schedule' => '* * * * *', 'type' => 'command', 'target' => 'cron:prune'];

        $blocked = $this->makeUser('admin');
        $blocked->forceFill(['is_blocked' => true])->save();
        $this->actAs($blocked);
        $this->getJson('/api/cron/jobs')->assertStatus(403)->assertJsonPath('is_blocked', true);
        $this->postJson('/api/cron/jobs', $body)->assertStatus(403);
        $this->postJson("/api/cron/jobs/{$job->id}/run")->assertStatus(403);
        $this->deleteJson("/api/cron/jobs/{$job->id}")->assertStatus(403);

        // The application's `verified` gate answers 400 (ResponseServer::emailVerifyFailed).
        $unverified = $this->makeUser('admin');
        $unverified->forceFill(['email_verified_at' => null])->save();
        $this->actAs($unverified);
        $this->getJson('/api/cron/jobs')->assertStatus(400)->assertJsonPath('email_verified', false);
        $this->postJson('/api/cron/jobs', $body)->assertStatus(400);
        $this->postJson("/api/cron/jobs/{$job->id}/run")->assertStatus(400);

        $otpPending = $this->makeUser('admin');
        $otpPending->forceFill(['otp_enabled' => true])->save();
        $this->actAs($otpPending);
        $this->getJson('/api/cron/jobs')->assertStatus(403)->assertJsonPath('otp_required', true);
        $this->postJson('/api/cron/jobs', $body)->assertStatus(403);
        $this->postJson("/api/cron/jobs/{$job->id}/run")->assertStatus(403);

        $this->assertDatabaseCount('cron_jobs', 1);
        $this->assertDatabaseCount('cron_job_runs', 0);
    }

    /**
     * Defence in depth: the resolver itself refuses a blocked administrator,
     * whatever route or command reaches it.
     */
    public function test_the_admin_resolver_refuses_a_blocked_administrator(): void
    {
        $resolver = app(AdminResolver::class);
        $this->assertTrue($resolver->isAdmin($this->admin));
        $this->assertFalse($resolver->isAdmin($this->member));
        $this->assertFalse($resolver->isAdmin(null));

        $this->admin->forceFill(['is_blocked' => true])->save();
        $this->assertFalse($resolver->isAdmin($this->admin->fresh()));
    }
}
