<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Console;

use Illuminate\Console\Command;
use SupabaseLaravel\Sync\Journal\Epoch;

/**
 * Shows the epoch clients see, or changes it.
 *
 *   php artisan sync:epoch             show it
 *   php artisan sync:epoch --rotate    every client drops its copy and starts again
 *
 * Run it with --rotate after anything that puts the database back in time
 * that the application cannot see by itself: `backup:restore --force` does
 * it on its own, a restore of the whole cluster or of a volume does not.
 */
class EpochCommand extends Command
{
    protected $signature = 'sync:epoch {--rotate : Give the database a new epoch}';

    protected $description = 'Show or rotate the synchronisation epoch';

    public function handle(Epoch $epoch): int
    {
        if ((bool) $this->option('rotate')) {
            $epoch->rotate();
            $this->components->info('The epoch was rotated: every client will resynchronise from scratch.');
        }

        $this->line($epoch->current());

        return self::SUCCESS;
    }
}
