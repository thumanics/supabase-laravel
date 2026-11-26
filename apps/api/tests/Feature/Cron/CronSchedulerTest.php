<?php

declare(strict_types=1);

namespace Tests\Feature\Cron;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Models\CronJobRun;
use Tests\Feature\Cron\Support\RecordingJob;

/**
 * The scheduler reads the table (pg_cron reads `cron.job` on every tick):
 * `schedule:run` with a frozen clock executes the due rows only, records
 * the runs, and never runs anything outside the allow list.
 */
class CronSchedulerTest extends CronTestCase
{
    public function test_the_active_jobs_of_the_table_are_registered_in_the_scheduler(): void
    {
        $this->cronJob(['name' => 'active-one', 'schedule' => '0 3 * * *']);
        $this->cronJob(['name' => 'inactive-one', 'active' => false]);
        $this->cronJob(['name' => 'not-allowed', 'target' => 'migrate:fresh']);
        $this->cronJob(['name' => 'broken', 'schedule' => 'not a cron']);

        $names = collect($this->freshSchedule()->events())->map(fn ($event) => $event->description)->all();

        $this->assertContains('cron:active-one (command cron:prune)', $names);
        $this->assertNotContains('cron:inactive-one (command cron:prune)', $names);
        $this->assertNotContains('cron:not-allowed (command migrate:fresh)', $names);
        $this->assertNotContains('cron:broken (command cron:prune)', $names);

        $event = collect($this->freshSchedule()->events())->first(fn ($event) => $event->description === 'cron:active-one (command cron:prune)');
        $this->assertSame('0 3 * * *', $event->expression);
        $this->assertSame('UTC', $event->timezone);
    }

    public function test_nothing_is_registered_when_the_package_is_disabled(): void
    {
        $this->cronJob(['name' => 'active-one']);
        config(['cron.enabled' => false]);

        $names = collect($this->freshSchedule()->events())->map(fn ($event) => $event->description)->all();

        $this->assertNotContains('cron:active-one (command cron:prune)', $names);
    }

    public function test_schedule_run_executes_the_due_jobs_at_a_frozen_time(): void
    {
        $due = $this->cronJob(['name' => 'due', 'schedule' => '0 3 * * *', 'timezone' => 'UTC']);
        $notDue = $this->cronJob(['name' => 'not-due', 'schedule' => '0 4 * * *', 'timezone' => 'UTC']);
        $inactive = $this->cronJob(['name' => 'inactive', 'schedule' => '0 3 * * *', 'active' => false]);
        // 03:00 UTC is 05:00 in Paris: a Paris job at 05:00 is due, a Paris job at 03:00 is not.
        $parisDue = $this->cronJob(['name' => 'paris-due', 'schedule' => '0 5 * * *', 'timezone' => 'Europe/Paris']);
        $parisNotDue = $this->cronJob(['name' => 'paris-not-due', 'schedule' => '0 3 * * *', 'timezone' => 'Europe/Paris']);

        // Old against the frozen time below, not against today: the test must not depend on the day it runs.
        $longAgo = Carbon::parse('2026-10-23 03:00:00')->subDays(40);
        $old = $due->runs()->create(['status' => CronJobRun::STATUS_SUCCEEDED, 'started_at' => $longAgo, 'finished_at' => $longAgo]);

        Carbon::setTestNow('2026-10-23 03:00:00');
        $this->freshSchedule();

        $this->artisan('schedule:run')->assertSuccessful();

        $runs = CronJobRun::query()->pluck('cron_job_id')->all();
        sort($runs);
        $this->assertSame([$due->id, $parisDue->id], $runs);

        $run = CronJobRun::query()->where('cron_job_id', $due->id)->sole();
        $this->assertSame(CronJobRun::STATUS_SUCCEEDED, $run->status);
        $this->assertSame(CronJobRun::TRIGGER_SCHEDULE, $run->trigger);
        $this->assertSame(0, $run->exit_code);
        $this->assertNotNull($run->finished_at);
        $this->assertNotNull($run->duration_ms);
        // The command really ran: the 40-day-old run of the same job was pruned (--days 7).
        $this->assertFalse(CronJobRun::query()->whereKey($old->id)->exists());

        $due->refresh();
        $this->assertSame('2026-10-23 03:00:00', $due->last_run_at?->toDateTimeString());
        $this->assertSame(CronJobRun::STATUS_SUCCEEDED, $due->last_status);
        $this->assertSame('2026-10-24 03:00:00', $due->next_run_at?->toDateTimeString());

        $this->assertNull($notDue->refresh()->last_run_at);
        $this->assertNull($inactive->refresh()->last_run_at);
        $this->assertNull($parisNotDue->refresh()->last_run_at);
    }

    public function test_a_job_class_is_scheduled_with_its_arguments(): void
    {
        config(['cron.allowed_jobs' => [RecordingJob::class]]);
        RecordingJob::$runs = [];
        $this->cronJob(['name' => 'record', 'schedule' => '*/15 * * * *', 'type' => CronJob::TYPE_JOB, 'target' => RecordingJob::class, 'arguments' => ['label' => 'scheduled', 'count' => 3]]);

        Carbon::setTestNow('2026-10-23 03:45:00');
        $this->freshSchedule();
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame([['scheduled', 3]], RecordingJob::$runs);
        $this->assertSame(CronJobRun::STATUS_SUCCEEDED, CronJobRun::query()->sole()->status);
    }

    public function test_a_row_outside_the_allow_list_is_never_executed(): void
    {
        // Written by hand (SQL), after the API checks: the runner refuses it.
        $job = $this->cronJob(['name' => 'wipe', 'schedule' => '* * * * *', 'target' => 'db:wipe']);
        $usersBefore = DB::table('users')->count();

        $this->actAs($this->admin);
        $this->postJson("/api/cron/jobs/{$job->id}/run")->assertStatus(202)->assertJsonPath('data.last_status', CronJobRun::STATUS_FAILED);

        $run = CronJobRun::query()->sole();
        $this->assertSame(CronJobRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('not in the cron allow list', (string) $run->error);
        $this->assertSame($usersBefore, DB::table('users')->count());
        $this->assertSame(1, DB::table('cron_jobs')->count());

        // Even if the row slipped into the scheduler, the allow list is read again at run time.
        config(['cron.allowed_commands' => array_merge(config('cron.allowed_commands'), ['db:wipe'])]);
        Carbon::setTestNow('2026-10-23 03:00:00');
        $this->freshSchedule();
        config(['cron.allowed_commands' => ['cron:prune']]);
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame(2, CronJobRun::query()->count());
        $this->assertSame(CronJobRun::STATUS_FAILED, CronJobRun::query()->latest('id')->first()?->status);
        $this->assertSame($usersBefore, DB::table('users')->count());
    }

    public function test_a_failing_command_is_recorded_as_failed_and_the_scheduler_goes_on(): void
    {
        $failing = $this->cronJob(['name' => 'failing', 'schedule' => '* * * * *', 'arguments' => ['--days' => 0]]);
        $next = $this->cronJob(['name' => 'next', 'schedule' => '* * * * *', 'arguments' => []]);

        Carbon::setTestNow('2026-10-23 03:00:00');
        $this->freshSchedule();
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame(CronJobRun::STATUS_FAILED, CronJobRun::query()->where('cron_job_id', $failing->id)->sole()->status);
        $this->assertSame(1, CronJobRun::query()->where('cron_job_id', $failing->id)->sole()->exit_code);
        $this->assertSame(CronJobRun::STATUS_SUCCEEDED, CronJobRun::query()->where('cron_job_id', $next->id)->sole()->status);
        $this->assertSame(CronJobRun::STATUS_FAILED, $failing->refresh()->last_status);
    }

    public function test_cron_prune_removes_the_old_runs_only(): void
    {
        $job = $this->cronJob();
        $job->runs()->create(['status' => CronJobRun::STATUS_SUCCEEDED, 'started_at' => now()->subDays(40), 'finished_at' => now()->subDays(40)]);
        $job->runs()->create(['status' => CronJobRun::STATUS_RUNNING, 'started_at' => now()->subDays(40)]);
        $kept = $job->runs()->create(['status' => CronJobRun::STATUS_FAILED, 'started_at' => now()->subDays(2), 'finished_at' => now()->subDays(2)]);

        $this->artisan('cron:prune')->assertSuccessful();

        $this->assertSame(2, CronJobRun::query()->count());
        $this->assertTrue(CronJobRun::query()->whereKey($kept->id)->exists());
        $this->artisan('cron:prune', ['--days' => 1])->assertSuccessful();
        $this->assertSame(1, CronJobRun::query()->count(), 'a running row is never pruned');
    }

    /**
     * The scheduler is a singleton resolved when the console kernel boots,
     * before the test wrote its rows: a fresh instance reads the table again
     * (what a new `schedule:run` process does every minute).
     */
    private function freshSchedule(): Schedule
    {
        $this->app->forgetInstance(Schedule::class);

        return $this->app->make(Schedule::class);
    }
}
