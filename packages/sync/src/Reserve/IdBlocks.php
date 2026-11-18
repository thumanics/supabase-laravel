<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Reserve;

use Illuminate\Database\Connection;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Sync\Support\Sql;

/**
 * The blocks of reserved identifiers (`sync_id_blocks`), read and written as
 * the service role: the table is not granted to the caller's role, so no SQL
 * of a request, however it is built, reaches another account's block.
 *
 * Every question is asked for ONE account (`user_id`): there is no way to
 * list, count or test the blocks of anybody else.
 */
class IdBlocks
{
    public function __construct(private readonly RlsManager $rls) {}

    private function db(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->rls->connection();

        return $connection;
    }

    /**
     * Serialises the reservations of one account for one table until the end
     * of the transaction, so two concurrent requests cannot both pass the caps.
     */
    public function lock(string $user, string $table): void
    {
        $this->rls->asService(fn (): mixed => $this->db()->selectOne(
            'select pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['sync-reserve|'.$user.'|'.$table],
        ));
    }

    /**
     * Ids handed to the account that no insert spent yet and that have not expired.
     */
    public function outstanding(string $user, string $table): int
    {
        return (int) $this->rls->asService(fn (): mixed => $this->db()->scalar(
            'select coalesce(sum(cardinality(ids) - cardinality(used_ids)), 0) from public.sync_id_blocks
             where user_id = ? and table_name = ? and expires_at > pg_catalog.clock_timestamp()',
            [$user, $table],
        ));
    }

    /**
     * Blocks of the account that have not expired (the rows every lookup scans).
     */
    public function liveBlocks(string $user, string $table): int
    {
        return (int) $this->rls->asService(fn (): mixed => $this->db()->scalar(
            'select count(*) from public.sync_id_blocks where user_id = ? and table_name = ? and expires_at > pg_catalog.clock_timestamp()',
            [$user, $table],
        ));
    }

    /**
     * Ids handed to the account during the last 24 hours, used or not.
     */
    public function reservedSince(string $user, string $table, int $hours): int
    {
        return (int) $this->rls->asService(fn (): mixed => $this->db()->scalar(
            'select coalesce(sum(cardinality(ids)), 0) from public.sync_id_blocks
             where user_id = ? and table_name = ? and created_at > pg_catalog.clock_timestamp() - make_interval(hours => ?)',
            [$user, $table, $hours],
        ));
    }

    /**
     * Takes `$count` values from the sequence of the table's key. nextval()
     * is atomic and its values are never given twice, whatever the
     * transaction that took them does afterwards: the ids are the account's
     * and nobody else's, and a rollback only burns them.
     *
     * @return list<int>
     */
    public function draw(string $table, string $keyColumn, int $count): array
    {
        return $this->rls->asService(function () use ($table, $keyColumn, $count): array {
            $sequence = $this->db()->scalar(
                'select pg_catalog.pg_get_serial_sequence(?, ?)',
                ['public.'.Sql::identifier($table), $keyColumn],
            );
            if (! is_string($sequence) || $sequence === '') {
                return [];
            }

            $csv = $this->db()->scalar(
                "select pg_catalog.array_to_string(pg_catalog.array_agg(pg_catalog.nextval(?::pg_catalog.regclass)), ',') from pg_catalog.generate_series(1, ?)",
                [$sequence, $count],
            );

            return array_map(intval(...), explode(',', (string) $csv));
        });
    }

    /**
     * @param  list<int>  $ids
     */
    public function store(string $user, string $table, array $ids, int $ttlDays): int
    {
        return (int) $this->rls->asService(fn (): mixed => $this->db()->scalar(
            'insert into public.sync_id_blocks (user_id, table_name, ids, expires_at)
             values (?, ?, ?::bigint[], pg_catalog.clock_timestamp() + make_interval(days => ?))
             returning extract(epoch from expires_at)::bigint',
            [$user, $table, '{'.implode(',', $ids).'}', $ttlDays],
        ));
    }

    /**
     * Spends one id of one of the account's own, unexpired blocks of this
     * table. True once only: an id already spent, an id of somebody else's
     * block, an id of an expired block or one that was never reserved all
     * answer false, and nothing tells them apart.
     *
     * The UPDATE locks the block's row: two requests spending the same id
     * wait for each other, and the second finds it spent.
     */
    public function spend(string $user, string $table, int $id): bool
    {
        return (bool) $this->rls->asService(fn (): int => $this->db()->affectingStatement(
            'update public.sync_id_blocks set used_ids = array_append(used_ids, ?::bigint)
             where user_id = ? and table_name = ? and ?::bigint = any(ids) and not (?::bigint = any(used_ids))
               and expires_at > pg_catalog.clock_timestamp()',
            [$id, $user, $table, $id, $id],
        ));
    }

    /**
     * Removes the blocks that expired. Their ids stay burnt: the sequence
     * is past them and nothing hands them out again; with the block gone no
     * insert can spend them either.
     */
    public function prune(): int
    {
        return (int) $this->rls->asService(fn (): int => $this->db()->affectingStatement(
            'delete from public.sync_id_blocks where expires_at < pg_catalog.clock_timestamp()',
        ));
    }
}
