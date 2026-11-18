<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Pull;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Sync\Journal\ChangeJournal;
use SupabaseLaravel\Sync\Journal\Epoch;
use SupabaseLaravel\Sync\Schema\JournalSchema;
use SupabaseLaravel\Sync\Support\Cursor;
use SupabaseLaravel\Sync\Support\SyncTables;

/**
 * What a client gets for `GET /sync/v1/pull`.
 *
 * Two modes behind one cursor:
 *
 *  - no cursor: a SNAPSHOT, one page of one table at a time (primary key
 *    order). Before the first page the server takes the journal boundary
 *    `B` (every transaction below it is finished and visible to anything read
 *    afterwards). The snapshot pages are read at later instants; whatever
 *    changes meanwhile is, or is not, in them. The cursor handed back when the
 *    last page was sent is `(B, 0)`, and the pull after it replays every
 *    journal entry from `B` on: a change that happened during the snapshot
 *    is read again from its current state, one that was already in a page is
 *    applied twice (a replay is idempotent). Nothing falls between the two
 *    because a change is either in a transaction below `B` (finished before
 *    the first page: in the snapshot) or at/above it (replayed).
 *
 *  - a cursor: the journal entries after it (see ChangeJournal), grouped by
 *    row, then each row is read again through the Data API's reader under the
 *    caller's role: a row found is an upsert, a row whose last entry is a
 *    delete is a tombstone, a row the caller no longer sees (or never saw) is
 *    `removed`. The three lists carry the key only, never anything else
 *    about a row the caller does not see.
 *
 * `resync: true` (nothing else is meaningful) when the client must drop its
 * copy: another epoch, a cursor older than what the prune kept, a truncated
 * table.
 */
class PullService
{
    public function __construct(
        private readonly RlsManager $rls,
        private readonly JournalSchema $schema,
        private readonly SyncTables $tables,
        private readonly ChangeJournal $journal,
        private readonly Epoch $epoch,
        private readonly TableReader $reader,
        private readonly Repository $config,
    ) {}

    /**
     * @param  list<string>  $requested
     * @return array<string, mixed>
     *
     * @throws RestException
     */
    public function pull(Request $request, array $requested, ?string $token, int $limit): array
    {
        /** @var array{epoch: string, installed: array<string, string>, pruned: array{int, int}|null, boundary: int} $state */
        $state = $this->rls->asService(fn (): array => [
            'epoch' => $this->epoch->current(),
            'installed' => $this->schema->installed(),
            'pruned' => $this->journal->prunedThrough(),
            'boundary' => $this->journal->boundary(),
        ]);

        $tables = $this->tables->resolve($requested, $state['installed']);
        $hash = Cursor::hashOf($tables);
        $caller = Cursor::callerOf($request);
        $cursor = $token === null ? null : Cursor::decode($token, $caller);

        // A cursor this server did not issue to this caller (forged, altered,
        // another account's): the client starts again, nothing is answered for it.
        if ($token !== null && $cursor === null) {
            return $this->resync($state['epoch'], 'invalid_cursor');
        }

        // The table's own listing authorization, before anything about it is
        // returned: a page of deletes only included.
        foreach ($tables as $table) {
            $this->reader->assertMayList($request, $table, $state['installed'][$table]);
        }

        if ($cursor !== null) {
            if ($cursor->epoch !== $state['epoch']) {
                return $this->resync($state['epoch'], 'epoch');
            }
            if ($cursor->tables !== $hash) {
                throw RestException::parse('The cursor belongs to another list of tables.', 'Use the cursor with the tables it was issued for.');
            }
            if ($state['pruned'] !== null && $cursor->isBefore($state['pruned'][0], $state['pruned'][1])) {
                return $this->resync($state['epoch'], 'cursor_expired');
            }
            if ($cursor->isSnapshot() && ! in_array($cursor->table, $tables, true)) {
                throw RestException::parse('The cursor belongs to another list of tables.');
            }
        }

        return $cursor === null || $cursor->isSnapshot()
            ? $this->snapshot($request, $tables, $hash, $cursor, $state, $limit, $caller)
            : $this->changes($request, $tables, $hash, $cursor, $state, $limit, $caller);
    }

    /**
     * @param  list<string>  $tables
     * @param  array{epoch: string, installed: array<string, string>, pruned: array{int, int}|null, boundary: int}  $state
     * @return array<string, mixed>
     */
    private function snapshot(Request $request, array $tables, string $hash, ?Cursor $cursor, array $state, int $limit, string $caller): array
    {
        $table = $cursor === null ? $tables[0] : (string) $cursor->table;
        $key = $state['installed'][$table];
        // The replay starts where the journal stood BEFORE the first page.
        $xid = $cursor === null ? $state['boundary'] : $cursor->xid;
        $seq = $cursor === null ? 0 : $cursor->seq;

        $page = $this->reader->page($request, $table, $key, $cursor === null ? null : $cursor->key, $limit);
        $lastKey = array_key_last($page['rows']);

        if ($page['more'] && $lastKey !== null) {
            $next = Cursor::snapshot($state['epoch'], $hash, $xid, $seq, $table, (string) $lastKey);
        } else {
            $position = array_search($table, $tables, true);
            $following = is_int($position) ? ($tables[$position + 1] ?? null) : null;
            // The last table done: the replay is next (hence `has_more`).
            $next = $following !== null
                ? Cursor::snapshot($state['epoch'], $hash, $xid, $seq, $following, null)
                : Cursor::change($state['epoch'], $hash, $xid, $seq);
        }

        return $this->response($state['epoch'], 'snapshot', [
            $table => $this->part($table, $key, array_values($page['rows']), [], [], false),
        ], $tables, $state['installed'], $next, true, $caller);
    }

    /**
     * @param  list<string>  $tables
     * @param  array{epoch: string, installed: array<string, string>, pruned: array{int, int}|null, boundary: int}  $state
     * @return array<string, mixed>
     */
    private function changes(Request $request, array $tables, string $hash, Cursor $cursor, array $state, int $limit, string $caller): array
    {
        /** @var list<array{seq: int, xid: int, table: string, key: string, op: string}> $entries */
        $entries = $this->rls->asService(fn (): array => $this->journal->after($tables, $cursor->xid, $cursor->seq, $state['boundary'], $limit + 1));

        $more = count($entries) > $limit;
        $entries = array_slice($entries, 0, $limit);

        // The last word on each row, in the order the rows were last touched.
        $last = [];
        foreach ($entries as $entry) {
            if ($entry['op'] === 'T') {
                return $this->resync($state['epoch'], 'truncated');
            }
            unset($last[$entry['table']][$entry['key']]);
            $last[$entry['table']][$entry['key']] = $entry['op'];
        }

        $result = [];
        foreach ($tables as $table) {
            $keyColumn = $state['installed'][$table];
            $deleted = [];
            $live = [];
            foreach ($last[$table] ?? [] as $key => $op) {
                if ($op === 'D') {
                    $deleted[] = (string) $key;
                } else {
                    $live[] = (string) $key;
                }
            }

            $rows = $live === [] ? [] : $this->reader->byKeys($request, $table, $keyColumn, $live);
            $removed = [];
            foreach ($live as $key) {
                if (! isset($rows[$key])) {
                    $removed[] = $key;
                }
            }

            $result[$table] = $this->part($table, $keyColumn, array_values($rows), $deleted, $removed, $deleted !== [] || $removed !== []);
        }

        if ($more) {
            $end = $entries[count($entries) - 1];
            $next = Cursor::change($state['epoch'], $hash, $end['xid'], $end['seq']);
        } else {
            // Everything of these tables below the boundary was delivered:
            // an idle client moves up to it, so that its cursor does not age
            // while other tables change.
            $next = $cursor->isBefore($state['boundary'], 0)
                ? Cursor::change($state['epoch'], $hash, $state['boundary'], 0)
                : $cursor;
        }

        return $this->response($state['epoch'], 'changes', $result, $tables, $state['installed'], $next, $more, $caller);
    }

    /**
     * What one table of an answer carries. A `shared` table names the keys
     * that were deleted or that the reader did not return. A `row_scoped`
     * table names NONE of them (a key the caller may not see says something
     * about other callers' rows, to anyone who pages the journal): it only
     * says whether there were any (`sweep`), and the client checks the keys it
     * holds against the Data API.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $deleted
     * @param  list<string>  $removed
     * @return array<string, mixed>
     */
    private function part(string $table, string $keyColumn, array $rows, array $deleted, array $removed, bool $swept): array
    {
        if ($this->tables->visibility($table) === SyncTables::SHARED) {
            return ['primary_key' => $keyColumn, 'visibility' => SyncTables::SHARED, 'upserts' => $rows, 'deleted' => $deleted, 'removed' => $removed];
        }

        return ['primary_key' => $keyColumn, 'visibility' => SyncTables::ROW_SCOPED, 'upserts' => $rows, 'sweep' => $swept];
    }

    /**
     * @param  array<string, array<string, mixed>>  $result
     * @param  list<string>  $tables
     * @param  array<string, string>  $installed
     * @return array<string, mixed>
     */
    private function response(string $epoch, string $mode, array $result, array $tables, array $installed, Cursor $next, bool $more, string $caller): array
    {
        foreach ($tables as $table) {
            $result[$table] ??= $this->part($table, $installed[$table], [], [], [], false);
        }

        return [
            'epoch' => $epoch,
            'resync' => false,
            'server_time' => now()->toIso8601String(),
            'mode' => $mode,
            'tables' => $result,
            'next_cursor' => $next->encode($caller),
            'has_more' => $more,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resync(string $epoch, string $reason): array
    {
        return [
            'epoch' => $epoch,
            'resync' => true,
            'server_time' => now()->toIso8601String(),
            'reason' => $reason,
            'mode' => 'resync',
            'tables' => (object) [],
            'next_cursor' => null,
            'has_more' => false,
        ];
    }

    public function pageSize(?int $requested): int
    {
        $max = max(1, (int) $this->config->get('sync.max_page_size', 1000));
        $default = max(1, (int) $this->config->get('sync.default_page_size', 200));

        return min($max, max(1, $requested ?? $default));
    }
}
