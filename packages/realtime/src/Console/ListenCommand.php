<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Realtime\Listener\NotificationListener;
use Throwable;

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

        // A database connection that drops (idle timeout, restart of the
        // server, network cut) used to end the command: nothing was broadcast
        // any more until somebody noticed. The listener now reconnects, with
        // a short growing pause, until its deadline.
        $failures = 0;

        while (true) {
            $startedAt = time();

            try {
                $listener->listen(
                    is_numeric($interval) ? (int) $interval : null,
                    static fn (NotificationListener $listener, int $iteration): bool => $deadline === null || time() < $deadline,
                );

                break;
            } catch (Throwable $exception) {
                if ($deadline !== null && time() >= $deadline) {
                    break;
                }

                // A listener that ran for a while was healthy: start the pauses over.
                $failures = time() - $startedAt > 60 ? 1 : $failures + 1;
                $pause = min(30, 2 ** min($failures, 5));

                report($exception);
                $this->warn(sprintf('Listener interrupted (%s). Reconnecting in %ds...', $exception->getMessage(), $pause));

                foreach (array_keys(DB::getConnections()) as $name) {
                    DB::purge($name);
                }

                sleep($pause);
            }
        }

        $this->info("{$listener->processed} change(s) broadcast, {$listener->notifications} notification(s) received.");

        return self::SUCCESS;
    }
}
