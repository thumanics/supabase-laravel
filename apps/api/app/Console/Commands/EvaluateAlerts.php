<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Studio\Alerts\AlertEvaluator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Judges every enabled alert rule, notifies the channels of those that fire
 * or resolve and purges the old history. Scheduled every minute
 * (routes/console.php); the time of its last run feeds /api/health.
 */
class EvaluateAlerts extends Command
{
    protected $signature = 'alerts:evaluate';

    protected $description = 'Evaluate the alert rules of Studio > Alerts and notify the channels';

    public function handle(AlertEvaluator $evaluator): int
    {
        if (! (bool) config('studio.alerts.enabled', true)) {
            Cache::forever(AlertEvaluator::HEARTBEAT_KEY, now()->getTimestamp());
            $this->components->info('Alerts are switched off (STUDIO_ALERTS).');

            return self::SUCCESS;
        }

        try {
            $result = $evaluator->run();
        } catch (Throwable $e) {
            $this->components->error('Alert evaluation failed: '.$e->getMessage());

            return self::SUCCESS;
        }

        $this->components->info("{$result['evaluated']} rule(s) evaluated, {$result['firing']} firing, {$result['errors']} error(s), {$result['purged']} old event(s) purged.");

        return self::SUCCESS;
    }
}
