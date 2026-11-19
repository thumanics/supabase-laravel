<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Studio\Reports\MetricsRecorder;
use Illuminate\Console\Command;

/**
 * Adds the finished minutes of the traffic counters of the cache to
 * studio_metric_buckets and purges the rows older than
 * studio.reports.retention_days. Scheduled every minute (routes/console.php).
 */
class FlushStudioMetrics extends Command
{
    protected $signature = 'studio:metrics-flush {--all : Also take the minute in progress}';

    protected $description = 'Flush the API traffic counters of the cache to the table of the Studio reports and purge the old ones';

    public function handle(MetricsRecorder $recorder): int
    {
        if (! $recorder->enabled()) {
            $this->components->info('Metrics are switched off (STUDIO_METRICS_ENABLED).');

            return self::SUCCESS;
        }

        $result = $recorder->flush((bool) $this->option('all'));
        $purged = $recorder->purge();

        $this->components->info("{$result['requests']} request(s) in {$result['rows']} row(s) written, {$purged} old row(s) purged.");

        return self::SUCCESS;
    }
}
