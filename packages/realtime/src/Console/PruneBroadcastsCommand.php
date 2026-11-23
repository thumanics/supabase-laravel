<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Console;

use Illuminate\Console\Command;
use SupabaseLaravel\Realtime\Broadcasts\BroadcastStore;

/**
 * php artisan realtime:prune-broadcasts: deletes the messages sent with
 * realtime.send() older than `realtime.broadcast.retention_days` (what a
 * replay can no longer reach). Schedule it daily.
 */
class PruneBroadcastsCommand extends Command
{
    protected $signature = 'realtime:prune-broadcasts';

    protected $description = 'Delete the database broadcasts older than the replay retention';

    public function handle(BroadcastStore $store): int
    {
        if ($store->schema()->connection()->getDriverName() !== 'pgsql') {
            $this->error('Realtime broadcasts need PostgreSQL.');

            return self::FAILURE;
        }

        $deleted = $store->prune();
        $this->info("{$deleted} broadcast(s) pruned (retention: {$store->retentionDays()} day(s)).");

        return self::SUCCESS;
    }
}
