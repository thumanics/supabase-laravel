<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Schema;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * DDL of the push ledger, `public.sync_mutations`.
 *
 *  - `id`: the client's mutation id (uuid), the idempotency key;
 *  - `user_id`: the caller it belongs to, as text (a numeric or a uuid key);
 *  - `table_name`, `row_key`: what it touched;
 *  - `outcome`: what was answered (`status`, and the data a replay needs);
 *  - `created_at`: for the retention.
 */
class MutationSchema
{
    public const TABLE = 'sync_mutations';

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
            create table if not exists public.sync_mutations (
                id uuid primary key,
                user_id text not null,
                table_name varchar(63) not null,
                row_key text not null,
                kind varchar(10) not null default 'update',
                outcome jsonb not null,
                created_at timestamptz not null default pg_catalog.clock_timestamp()
            );
            create index if not exists sync_mutations_created_at_index on public.sync_mutations (created_at);
            create index if not exists sync_mutations_user_index on public.sync_mutations (user_id);
            SQL);
    }

    /**
     * Step 4: a ledger created by step 3 has no `kind` yet (update, insert or
     * delete: a replay of an id as another kind is refused).
     */
    public function addKind(): void
    {
        $this->connection()->getPdo()->exec("alter table public.sync_mutations add column if not exists kind varchar(10) not null default 'update'");
    }

    public function drop(): void
    {
        $this->connection()->getPdo()->exec('drop table if exists public.sync_mutations');
    }
}
