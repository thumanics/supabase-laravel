<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Schema;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * DDL of the identifier reservations, `public.sync_id_blocks`.
 *
 *  - `user_id`, `table_name`: whose block, for which table;
 *  - `ids`: the identifiers handed out, each one taken from the table's own
 *    sequence with nextval(), so no other writer can ever receive one of them
 *    (they need not be consecutive: an online insert may take the value
 *    between two of ours);
 *  - `used_ids`: those already spent by an insert (an id is spent once);
 *  - `expires_at`: after it the block is refused, then removed by sync:prune.
 *    The ids of an expired block are burnt: the sequence has moved past them
 *    and nothing ever hands them out again.
 */
class IdBlockSchema
{
    public const TABLE = 'sync_id_blocks';

    public function __construct(private readonly ConnectionResolverInterface $db) {}

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->db->connection();

        return $connection;
    }

    public function create(): void
    {
        $this->connection()->getPdo()->exec(<<<'SQL'
            create table if not exists public.sync_id_blocks (
                id bigint generated always as identity primary key,
                user_id text not null,
                table_name varchar(63) not null,
                ids bigint[] not null,
                used_ids bigint[] not null default '{}',
                created_at timestamptz not null default pg_catalog.clock_timestamp(),
                expires_at timestamptz not null
            );
            create index if not exists sync_id_blocks_owner_index on public.sync_id_blocks (user_id, table_name);
            create index if not exists sync_id_blocks_expires_at_index on public.sync_id_blocks (expires_at);
            SQL);
    }

    public function drop(): void
    {
        $this->connection()->getPdo()->exec('drop table if exists public.sync_id_blocks');
    }
}
