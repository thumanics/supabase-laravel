<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Schema;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use RuntimeException;
use SupabaseLaravel\Sync\Support\Sql;

/**
 * DDL of the change journal: the two tables, the capture function and the
 * triggers of the synchronised tables. Every method executes at once on the
 * default connection.
 *
 * The capture function is SECURITY DEFINER: the writer runs under the
 * `authenticated` role (rls middleware) and has no privilege on the journal,
 * the function, owned by the migration role, writes it on their behalf, in
 * the writer's own transaction (a rolled back write leaves nothing).
 * `search_path = ''` so nothing can shadow pg_catalog.
 */
class JournalSchema
{
    public const SCHEMA = 'sync';

    public const FUNCTION = 'sync.capture_changes';

    public const JOURNAL = 'sync_changes';

    public const META = 'sync_meta';

    public const ROW_TRIGGER = 'sync_capture';

    public const TRUNCATE_TRIGGER = 'sync_capture_truncate';

    public function __construct(private readonly ConnectionResolverInterface $db) {}

    public function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->db->connection();

        return $connection;
    }

    /**
     * `xid8` and `pg_current_snapshot()` need PostgreSQL 13.
     *
     * @throws RuntimeException
     */
    public function assertSupported(): void
    {
        $version = (int) $this->connection()->scalar('show server_version_num');

        if ($version < 130000) {
            throw new RuntimeException('The change journal needs PostgreSQL 13 or later (xid8, pg_current_snapshot()).');
        }
    }

    /**
     * `xid` is the transaction id (xid8) of the writer: it is NOT in commit
     * order, the reader only delivers the entries of transactions that are
     * finished (see ChangeJournal).
     */
    public function createTables(): void
    {
        $journal = Sql::identifier(self::JOURNAL);
        $meta = Sql::identifier(self::META);

        $this->connection()->getPdo()->exec(<<<SQL
            create table if not exists public.{$journal} (
                seq bigint generated always as identity primary key,
                xid xid8 not null default pg_catalog.pg_current_xact_id(),
                table_name varchar(63) not null,
                row_key text not null,
                op char(1) not null check (op in ('I', 'U', 'D', 'T')),
                created_at timestamptz not null default pg_catalog.clock_timestamp()
            );
            create index if not exists sync_changes_table_cursor_index on public.{$journal} (table_name, xid, seq);
            create index if not exists sync_changes_created_at_index on public.{$journal} (created_at);

            create table if not exists public.{$meta} (
                key varchar(64) primary key,
                value text not null,
                updated_at timestamptz not null default pg_catalog.now()
            );
            insert into public.{$meta} (key, value) values ('epoch', gen_random_uuid()::text) on conflict (key) do nothing;
            SQL);
    }

    public function dropTables(): void
    {
        $this->connection()->getPdo()->exec(sprintf(
            'drop table if exists public.%s, public.%s',
            Sql::identifier(self::JOURNAL),
            Sql::identifier(self::META),
        ));
    }

    /**
     * The trigger function. Its first argument (TG_ARGV[0]) is the name of
     * the primary key column. An update that changes the key is a delete of
     * the old key and an update of the new one. TRUNCATE writes one `T`
     * entry: the clients of the table start again.
     */
    public function installFunction(): void
    {
        $schema = Sql::identifier(self::SCHEMA);
        $journal = Sql::identifier(self::JOURNAL);

        $this->connection()->getPdo()->exec(<<<SQL
            create schema if not exists {$schema};

            create or replace function sync.capture_changes() returns trigger
            language plpgsql
            security definer
            set search_path = ''
            as \$\$
            declare
                v_key text;
                v_old text;
            begin
                if TG_OP = 'TRUNCATE' then
                    insert into public.{$journal} (table_name, row_key, op) values (TG_TABLE_NAME, '', 'T');

                    return null;
                end if;

                -- Only the key column is read, cast to text: turning the whole
                -- row into JSON fails on a database whose encoding is
                -- SQL_ASCII as soon as another column holds a non-ASCII
                -- character, and costs for nothing on wide rows.
                if TG_OP = 'DELETE' then
                    execute pg_catalog.format('select (\$1).%I::text', TG_ARGV[0]) into v_old using OLD;

                    insert into public.{$journal} (table_name, row_key, op)
                    values (TG_TABLE_NAME, v_old, 'D');

                    return null;
                end if;

                execute pg_catalog.format('select (\$1).%I::text', TG_ARGV[0]) into v_key using NEW;

                if TG_OP = 'UPDATE' then
                    execute pg_catalog.format('select (\$1).%I::text', TG_ARGV[0]) into v_old using OLD;

                    if v_old is distinct from v_key then
                        insert into public.{$journal} (table_name, row_key, op) values (TG_TABLE_NAME, v_old, 'D');
                    end if;
                end if;

                insert into public.{$journal} (table_name, row_key, op)
                values (TG_TABLE_NAME, v_key, case when TG_OP = 'INSERT' then 'I' else 'U' end);

                return null;
            end
            \$\$;
            SQL);
    }

    public function dropFunction(): void
    {
        $this->connection()->statement(sprintf('drop function if exists %s() cascade', self::FUNCTION));
    }

    /**
     * The single primary key column of a table of the `public` schema.
     *
     * @throws RuntimeException when the table does not exist or its key is not one column
     */
    public function primaryKey(string $table): string
    {
        $name = Sql::name($table);

        $exists = $this->connection()->scalar("select to_regclass('public.\"{$name}\"') is not null");
        if ($exists !== true) {
            throw new RuntimeException("The table [{$table}] does not exist.");
        }

        $columns = $this->connection()->select(
            'select a.attname from pg_catalog.pg_index i join pg_catalog.pg_attribute a on a.attrelid = i.indrelid and a.attnum = any (i.indkey) where i.indrelid = ?::regclass and i.indisprimary',
            ["public.\"{$name}\""],
        );

        if (count($columns) !== 1) {
            throw new RuntimeException("The table [{$table}] needs a primary key of exactly one column to be synchronised.");
        }

        return (string) $columns[0]->attname;
    }

    /**
     * (Re)installs the capture triggers of a table; idempotent.
     *
     * @return string the primary key column
     *
     * @throws RuntimeException
     */
    public function install(string $table): string
    {
        $key = $this->primaryKey($table);
        $quoted = 'public.'.Sql::identifier($table);
        $argument = Sql::literal(Sql::name($key));

        $this->remove($table);

        $this->connection()->getPdo()->exec(sprintf(
            'create trigger %s after insert or update or delete on %s for each row execute function %s(%s);'
            .'create trigger %s after truncate on %s for each statement execute function %s(%s);',
            self::ROW_TRIGGER, $quoted, self::FUNCTION, $argument,
            self::TRUNCATE_TRIGGER, $quoted, self::FUNCTION, $argument,
        ));

        return $key;
    }

    public function remove(string $table): void
    {
        $quoted = 'public.'.Sql::identifier($table);

        $this->connection()->getPdo()->exec(sprintf(
            'drop trigger if exists %s on %s;drop trigger if exists %s on %s;',
            self::ROW_TRIGGER, $quoted, self::TRUNCATE_TRIGGER, $quoted,
        ));
    }

    /**
     * Tables of the `public` schema carrying the capture trigger, with the
     * primary key column it was installed with.
     *
     * @return array<string, string>
     */
    public function installed(): array
    {
        $rows = $this->connection()->select(<<<'SQL'
            select c.relname as table_name, split_part(encode(t.tgargs, 'escape'), '\000', 1) as key
            from pg_catalog.pg_trigger t
            join pg_catalog.pg_class c on c.oid = t.tgrelid
            join pg_catalog.pg_namespace n on n.oid = c.relnamespace
            where t.tgname = ? and not t.tgisinternal and n.nspname = 'public'
            SQL, [self::ROW_TRIGGER]);

        $installed = [];
        foreach ($rows as $row) {
            $installed[(string) $row->table_name] = (string) $row->key;
        }

        return $installed;
    }
}
