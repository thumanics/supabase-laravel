<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Console;

use Illuminate\Console\Command;
use SupabaseLaravel\Sync\Journal\ChangeJournal;

/**
 * Removes the journal entries older than `sync.retention_days` (35 by
 * default). A client whose cursor is older than the newest entry removed is
 * told to start again. Scheduled daily by the application.
 */
class PruneCommand extends Command
{
    protected $signature = 'sync:prune {--days= : Days to keep (default: sync.retention_days)}';

    protected $description = 'Remove the change-journal entries older than the retention';

    public function handle(ChangeJournal $journal): int
    {
        $option = $this->option('days');
        $days = max(0, is_numeric($option) ? (int) $option : (int) config('sync.retention_days', 35));

        $removed = $journal->prune($days);

        $this->components->info("Removed {$removed} journal entries older than {$days} days.");

        return self::SUCCESS;
    }
}
