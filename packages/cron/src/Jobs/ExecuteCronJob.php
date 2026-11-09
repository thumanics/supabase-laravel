<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use SupabaseLaravel\Cron\Actions\RunCronJob;
use SupabaseLaravel\Cron\Jobs\Middleware\SkipOverlappingRun;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Models\CronJobRun;

/**
 * Queued execution of one scheduled job: `schedule:run` (or the "run now"
 * endpoint) only enqueues this, the queue worker does the work and records
 * the run. One execution per job at a time: the overlap lock lives
 * `$timeout` + 60 seconds, so a worker killed mid-run (Horizon timeout,
 * OOM, redeploy) never leaves the job locked for good, and an execution
 * dropped because the lock is held is logged (SkipOverlappingRun).
 */
final class ExecuteCronJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const LOCK_GRACE_SECONDS = 60;

    public int $tries = 1;

    /**
     * Seconds the execution may run on the worker (`cron.timeout`).
     */
    public int $timeout;

    public function __construct(
        public readonly int $cronJobId,
        public readonly string $trigger = CronJobRun::TRIGGER_SCHEDULE,
        ?int $timeout = null,
    ) {
        $this->timeout = max(1, $timeout ?? (int) config('cron.timeout', 3600));
    }

    public function handle(RunCronJob $runner): void
    {
        $job = CronJob::query()->find($this->cronJobId);

        if ($job === null || (! $job->active && $this->trigger === CronJobRun::TRIGGER_SCHEDULE)) {
            return;
        }

        $runner->run($job, $this->trigger);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new SkipOverlappingRun($this->lockKey(), $this->timeout + self::LOCK_GRACE_SECONDS)];
    }

    /**
     * Key of the overlap lock of this scheduled job (one per cron_jobs row).
     */
    public function lockKey(): string
    {
        return 'cron-job:'.$this->cronJobId;
    }

    public function displayName(): string
    {
        return 'cron:'.$this->cronJobId;
    }
}
