<?php

declare(strict_types=1);

namespace Tests\Feature\Cron;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mockery;
use SupabaseLaravel\Cron\Jobs\ExecuteCronJob;
use SupabaseLaravel\Cron\Models\CronJobRun;

/**
 * One execution per scheduled job at a time, with a lock that expires:
 * a worker killed mid-run (Horizon timeout, OOM, redeploy) never leaves
 * the job locked for good, and a dropped execution is logged.
 */
class CronOverlapTest extends CronTestCase
{
    public function test_the_execution_carries_the_configured_timeout(): void
    {
        config(['cron.timeout' => 120]);
        $this->assertSame(120, (new ExecuteCronJob(1))->timeout);
        $this->assertSame(10, (new ExecuteCronJob(1, CronJobRun::TRIGGER_MANUAL, 10))->timeout);
        $this->assertSame(1, (new ExecuteCronJob(1, CronJobRun::TRIGGER_MANUAL, 0))->timeout, 'never a lock without expiry');
    }

    public function test_an_execution_is_skipped_with_a_warning_while_the_lock_is_held_and_runs_again_once_it_expired(): void
    {
        config(['cron.timeout' => 30]);
        $job = $this->cronJob(['arguments' => []]);
        $execution = new ExecuteCronJob($job->id, CronJobRun::TRIGGER_MANUAL);
        $middleware = $execution->middleware()[0];
        $this->assertSame(30 + ExecuteCronJob::LOCK_GRACE_SECONDS, $middleware->expiresAfter);

        // A worker killed mid-run: its lock stays until it expires.
        Carbon::setTestNow('2026-10-23 03:00:00');
        $this->assertTrue(Cache::lock($middleware->getLockKey($execution), $middleware->expiresAfter)->get());

        Log::spy();
        ExecuteCronJob::dispatch($job->id, CronJobRun::TRIGGER_MANUAL);

        $this->assertSame(0, CronJobRun::query()->count(), 'the execution is dropped while the lock is held');
        Log::shouldHaveReceived('warning')->once()->with(
            'Cron execution skipped: the previous run still holds the lock',
            Mockery::on(fn (array $context): bool => $context['lock'] === $middleware->getLockKey($execution)),
        );

        // Not yet expired: still dropped.
        Carbon::setTestNow('2026-10-23 03:01:29');
        ExecuteCronJob::dispatch($job->id, CronJobRun::TRIGGER_MANUAL);
        $this->assertSame(0, CronJobRun::query()->count());

        // Expired (timeout + grace): the job runs again, and releases its own lock afterwards.
        Carbon::setTestNow('2026-10-23 03:01:31');
        ExecuteCronJob::dispatch($job->id, CronJobRun::TRIGGER_MANUAL);
        $this->assertSame(CronJobRun::STATUS_SUCCEEDED, CronJobRun::query()->sole()->status);

        ExecuteCronJob::dispatch($job->id, CronJobRun::TRIGGER_MANUAL);
        $this->assertSame(2, CronJobRun::query()->count());
    }
}
