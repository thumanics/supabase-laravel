<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Cron\Models\CronJobRun;

/**
 * Removes the run history older than `cron.retention_days` (pg_cron keeps
 * `cron.job_run_details` for ever unless a job deletes old rows; this is
 * that job, and it is in the default allow list so it can schedule itself).
 */
class PruneRunsCommand extends Command
{
    protected $signature = 'cron:prune {--days= : Keep the runs of the last N days (default: cron.retention_days)}';

    protected $description = 'Delete the scheduled job runs older than the retention period';

    public function handle(): int
    {
        $days = $this->option('days');
        $days = is_numeric($days) ? (int) $days : (int) config('cron.retention_days', 30);

        if ($days < 1) {
            $this->components->error('The retention must be at least one day.');

            return self::FAILURE;
        }

        $before = Carbon::now()->subDays($days);
        $deleted = 0;

        CronJobRun::query()
            ->where('started_at', '<', $before)
            ->whereIn('status', [CronJobRun::STATUS_SUCCEEDED, CronJobRun::STATUS_FAILED])
            ->orderBy('id')
            ->chunkById(500, function ($runs) use (&$deleted): void {
                $deleted += CronJobRun::query()->whereKey($runs->modelKeys())->delete();
            });

        $this->components->info("{$deleted} run(s) older than {$days} day(s) deleted.");

        return self::SUCCESS;
    }
}
