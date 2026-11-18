<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Console;

use Illuminate\Console\Command;
use SupabaseLaravel\Sync\Journal\ChangeJournal;
use SupabaseLaravel\Sync\Push\MutationLedger;

/**
 * Removes the journal entries older than `sync.retention_days` (35 by
 * default). A client whose cursor is older than the newest entry removed is
 * told to start again. Scheduled daily by the application.
 */
class PruneCommand extends Command
{
    protected $signature = 'sync:prune {--days= : Days to keep the journal (default: sync.retention_days)}';

    protected $description = 'Remove the change-journal entries and the push ledger entries older than their retention';

    public function handle(ChangeJournal $journal, MutationLedger $ledger): int
    {
        $option = $this->option('days');
        $days = max(0, is_numeric($option) ? (int) $option : (int) config('sync.retention_days', 35));

        $removed = $journal->prune($days);

        $this->components->info("Removed {$removed} journal entries older than {$days} days.");

        // The ledger of the push is kept longer than the longest offline period.
        $ledgerDays = max(0, (int) config('sync.push.retention_days', 45));
        $forgotten = $ledger->prune($ledgerDays);

        $this->components->info("Removed {$forgotten} handled mutations older than {$ledgerDays} days.");

        return self::SUCCESS;
    }
}
