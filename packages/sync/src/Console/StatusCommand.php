<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Sync\Journal\ChangeJournal;
use SupabaseLaravel\Sync\Journal\Epoch;

/**
 * `php artisan sync:status`: how much the synchronisation tables hold, so an
 * operator can see them grow before `sync:prune` has anything to do. Read-only:
 * a few aggregates, no row content, nothing written. Operator tool only (the
 * only place that counts across accounts).
 */
class StatusCommand extends Command
{
    protected $signature = 'sync:status {--json : Print the figures as JSON}';

    protected $description = 'Show the size of the change journal, the push ledger and the reserved identifier blocks';

    public function handle(RlsManager $rls, ChangeJournal $journal, Epoch $epoch): int
    {
        /** @var Connection $db */
        $db = $rls->connection();

        /** @var array<string, mixed> $figures */
        $figures = $rls->asService(function () use ($db, $journal, $epoch): array {
            $changes = $db->selectOne('select count(*) as total, min(created_at) as oldest, max(created_at) as newest from public.sync_changes');
            $ledger = $db->selectOne('select count(*) as total, count(distinct user_id) as accounts, min(created_at) as oldest from public.sync_mutations');
            $blocks = $db->selectOne(
                'select count(*) as total,
                        count(*) filter (where expires_at > pg_catalog.clock_timestamp()) as live,
                        coalesce(sum(cardinality(ids) - cardinality(used_ids)) filter (where expires_at > pg_catalog.clock_timestamp()), 0) as outstanding_ids,
                        min(expires_at) as soonest_expiry
                   from public.sync_id_blocks'
            );
            $pruned = $journal->prunedThrough();

            return [
                'epoch' => $epoch->current(),
                'journal' => [
                    'entries' => (int) ($changes->total ?? 0),
                    'oldest' => $changes->oldest ?? null,
                    'newest' => $changes->newest ?? null,
                    'pruned_through' => $pruned === null ? null : $pruned[0].':'.$pruned[1],
                    'retention_days' => (int) config('sync.retention_days', 35),
                ],
                'ledger' => [
                    'rows' => (int) ($ledger->total ?? 0),
                    'accounts' => (int) ($ledger->accounts ?? 0),
                    'oldest' => $ledger->oldest ?? null,
                    'retention_days' => (int) config('sync.push.retention_days', 45),
                ],
                'id_blocks' => [
                    'blocks' => (int) ($blocks->total ?? 0),
                    'live_blocks' => (int) ($blocks->live ?? 0),
                    'outstanding_ids' => (int) ($blocks->outstanding_ids ?? 0),
                    'soonest_expiry' => $blocks->soonest_expiry ?? null,
                    'ttl_days' => (int) config('sync.reserve.ttl_days', 60),
                ],
            ];
        });

        if ($this->option('json')) {
            $this->line((string) json_encode($figures, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        /** @var array{epoch: string, journal: array<string, mixed>, ledger: array<string, mixed>, id_blocks: array<string, mixed>} $figures */
        $this->components->twoColumnDetail('Epoch', (string) $figures['epoch']);
        $this->components->twoColumnDetail('Journal entries', (string) $figures['journal']['entries']);
        $this->components->twoColumnDetail('Journal oldest entry', (string) ($figures['journal']['oldest'] ?? 'none'));
        $this->components->twoColumnDetail('Journal pruned through', (string) ($figures['journal']['pruned_through'] ?? 'never'));
        $this->components->twoColumnDetail('Ledger rows', $figures['ledger']['rows'].' ('.$figures['ledger']['accounts'].' accounts)');
        $this->components->twoColumnDetail('Ledger oldest row', (string) ($figures['ledger']['oldest'] ?? 'none'));
        $this->components->twoColumnDetail('Id blocks (live / total)', $figures['id_blocks']['live_blocks'].' / '.$figures['id_blocks']['blocks']);
        $this->components->twoColumnDetail('Outstanding reserved ids', (string) $figures['id_blocks']['outstanding_ids']);

        return self::SUCCESS;
    }
}
