<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use SupabaseLaravel\Realtime\Listener\NotificationListener;

/**
 * Long-running consumer of the outbox (run it under a supervisor):
 *
 *   php artisan realtime:listen                 LISTEN forever, drain on NOTIFY and every interval
 *   php artisan realtime:listen --timeout=3600  stop after an hour (the supervisor restarts it)
 *   php artisan realtime:listen --drain         broadcast what is pending, then exit (cron, tests)
 */
class ListenCommand extends Command
{
    protected $signature = 'realtime:listen
        {--drain : Broadcast the pending changes and exit}
        {--timeout=0 : Seconds before the listener exits (0 = never)}
        {--interval= : Seconds between two drains when no NOTIFY arrives}';

    protected $description = 'Broadcast the database changes captured in the realtime outbox';

    public function handle(NotificationListener $listener, Repository $config): int
    {
        if (! (bool) $config->get('realtime.enabled', true)) {
            $this->error('Realtime is disabled (REALTIME_ENABLED).');

            return self::FAILURE;
        }

        if ((bool) $this->option('drain')) {
            $count = $listener->drain();
            $this->info("{$count} change(s) broadcast.");

            return self::SUCCESS;
        }

        $timeout = max(0, (int) $this->option('timeout'));
        $interval = $this->option('interval');
        $deadline = $timeout > 0 ? time() + $timeout : null;

        $this->info(sprintf('Listening on the outbox%s...', $deadline === null ? '' : " for {$timeout}s"));

        $listener->listen(
            is_numeric($interval) ? (int) $interval : null,
            static fn (NotificationListener $listener, int $iteration): bool => $deadline === null || time() < $deadline,
        );

        $this->info("{$listener->processed} change(s) broadcast, {$listener->notifications} notification(s) received.");

        return self::SUCCESS;
    }
}
