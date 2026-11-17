<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Journal;

use Illuminate\Database\Connection;
use SupabaseLaravel\Rls\RlsManager;

/**
 * Reads and prunes the change journal.
 *
 * Why not a plain sequence as the cursor: `seq` is given when the trigger
 * runs, not when the writer commits. Two transactions can commit in the
 * reverse order of their inserts, and a reader that has seen entry 6 would
 * never see entry 5 committed afterwards.
 *
 * What is done instead (the pg_snapshot scheme of Skytools/PgQ): each entry
 * carries the transaction id (`xid`, xid8) of its writer, and a read only
 * delivers the entries of transactions that are FINISHED, those whose xid is
 * below `pg_snapshot_xmin(pg_current_snapshot())`, ordered by `(xid, seq)`.
 * Every transaction that started before the snapshot and is still running
 * has an xid at or above that bound, so while a transaction is open the
 * cursor does not go past it for anyone: late commits delay delivery, they
 * are never skipped. A transaction that begins later gets a larger xid.
 * The cursor is the `(xid, seq)` of the last entry delivered.
 *
 * These methods read tables the caller's role cannot see: call them inside
 * `RlsManager::asService()`.
 */
class ChangeJournal
{
    /** `sync_meta` key: the last `xid:seq` removed by the prune. */
    private const PRUNED = 'pruned_through';

    public function __construct(private readonly RlsManager $rls) {}

    private function db(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->rls->connection();

        return $connection;
    }

    /**
     * The bound below which every transaction is finished (xid8 as an
     * integer): a snapshot of the database taken now sees everything those
     * transactions wrote. Never decreases.
     */
    public function boundary(): int
    {
        return (int) $this->db()->scalar('select pg_catalog.pg_snapshot_xmin(pg_catalog.pg_current_snapshot())::text');
    }

    /**
     * Entries of `$tables` after `(xid, seq)` and before `$boundary`, oldest
     * first.
     *
     * @param  list<string>  $tables
     * @return list<array{seq: int, xid: int, table: string, key: string, op: string}>
     */
    public function after(array $tables, int $xid, int $seq, int $boundary, int $limit): array
    {
        if ($tables === []) {
            return [];
        }

        $in = implode(',', array_fill(0, count($tables), '?'));
        $rows = $this->db()->select(
            "select seq, xid::text as xid, table_name, row_key, op from public.sync_changes
             where table_name in ({$in})
               and (xid, seq) > (cast(? as xid8), ?)
               and xid < cast(? as xid8)
             order by xid, seq
             limit ?",
            [...$tables, (string) $xid, $seq, (string) $boundary, $limit],
        );

        $entries = [];
        foreach ($rows as $row) {
            $entries[] = [
                'seq' => (int) $row->seq,
                'xid' => (int) $row->xid,
                'table' => (string) $row->table_name,
                'key' => (string) $row->row_key,
                'op' => (string) $row->op,
            ];
        }

        return $entries;
    }

    /**
     * `[xid, seq]` of the newest entry the prune removed, null while nothing
     * was pruned. A cursor before it may have missed entries: resync.
     *
     * @return array{int, int}|null
     */
    public function prunedThrough(): ?array
    {
        $value = $this->db()->scalar('select value from public.sync_meta where key = ?', [self::PRUNED]);

        if (! is_string($value) || ! str_contains($value, ':')) {
            return null;
        }

        [$xid, $seq] = explode(':', $value, 2);

        return [(int) $xid, (int) $seq];
    }

    /**
     * Removes the entries older than `$days` days and remembers the newest
     * one removed.
     *
     * @return int entries removed
     */
    public function prune(int $days): int
    {
        $db = $this->db();

        return $db->transaction(function () use ($db, $days): int {
            // Entries are not in (xid, seq) order of creation time: the
            // newest one removed becomes the mark below which a cursor is
            // told to start again, whatever the older ones that stay.
            $result = $db->selectOne(
                "with gone as (
                    delete from public.sync_changes where created_at < pg_catalog.now() - make_interval(days => ?)
                    returning xid, seq
                 )
                 select (select count(*) from gone) as removed,
                        (select xid::text || ':' || seq::text from gone order by xid desc, seq desc limit 1) as newest",
                [$days],
            );

            $removed = (int) ($result->removed ?? 0);
            if ($removed === 0 || ! is_string($result->newest ?? null)) {
                return 0;
            }

            // The mark only ever moves forward.
            [$xid, $seq] = array_map('intval', explode(':', $result->newest, 2));
            $current = $this->prunedThrough();
            if ($current === null || $current[0] < $xid || ($current[0] === $xid && $current[1] < $seq)) {
                $db->statement(
                    'insert into public.sync_meta (key, value) values (?, ?)
                     on conflict (key) do update set value = excluded.value, updated_at = pg_catalog.now()',
                    [self::PRUNED, $result->newest],
                );
            }

            return $removed;
        });
    }
}
