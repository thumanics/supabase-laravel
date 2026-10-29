<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use SupabaseLaravel\Cron\Actions\RunCronJob;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Models\CronJobRun;

/**
 * Queued execution of one scheduled job: `schedule:run` (or the "run now"
 * endpoint) only enqueues this, the queue worker does the work and records
 * the run. One execution per job at a time.
 */
final class ExecuteCronJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly int $cronJobId,
        public readonly string $trigger = CronJobRun::TRIGGER_SCHEDULE,
    ) {}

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
        return [(new WithoutOverlapping('cron-job:'.$this->cronJobId))->dontRelease()];
    }

    public function displayName(): string
    {
        return 'cron:'.$this->cronJobId;
    }
}
