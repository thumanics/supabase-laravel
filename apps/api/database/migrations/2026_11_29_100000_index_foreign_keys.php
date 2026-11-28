<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An index on the columns of every foreign key of the schema `public` that
 * no index starts with (advisor rule fk_without_index, same detection):
 * without one, deleting or updating a parent row scans the whole child
 * table, and so does every join on the key. The tables of the packages are
 * covered as well, whatever created them, since the foreign keys are read
 * from the catalog when the migration runs.
 *
 * Named as the advisor suggests, `<table>_<columns>_idx` cut at 63 bytes;
 * when that name is already taken by another relation, the columns part is
 * shortened and followed by a hash of the table and the columns. Before
 * each index the key is checked again, so two foreign keys on the same
 * columns get one index, and an index on a partitioned table (which covers
 * its partitions) is not doubled on them. Plain CREATE INDEX: the migration
 * runs with the application stopped or idle, the tables are small.
 *
 * A table the connection role may not index (not its owner) is skipped with
 * a warning; whatever is left without an index is reported at the end.
 *
 * down() drops nothing: the names depend on what existed when up() ran, and
 * an index on a foreign key is never wrong to keep.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::connection()->unprepared(<<<'SQL'
            do $$
            declare
                fk record;
                index_name text;
                remaining int;
            begin
                for fk in
                    select con.conrelid as relid, con.conkey as keys, t.relname as table_name, con.conname as constraint_name,
                           con.conrelid::regclass::text as target,
                           (select string_agg(pg_catalog.quote_ident(a.attname), ', ' order by pg_catalog.array_position(con.conkey, a.attnum))
                              from pg_catalog.pg_attribute a where a.attrelid = con.conrelid and a.attnum = any(con.conkey)) as columns_sql,
                           (select string_agg(a.attname, '_' order by pg_catalog.array_position(con.conkey, a.attnum))
                              from pg_catalog.pg_attribute a where a.attrelid = con.conrelid and a.attnum = any(con.conkey)) as columns_name
                    from pg_catalog.pg_constraint con
                    join pg_catalog.pg_class t on t.oid = con.conrelid
                    join pg_catalog.pg_namespace n on n.oid = t.relnamespace
                    where con.contype = 'f' and n.nspname = 'public'
                    order by t.relispartition, t.relname, con.conname
                loop
                    continue when exists (
                        select 1 from pg_catalog.pg_index i
                        where i.indrelid = fk.relid
                          and i.indisvalid
                          and i.indpred is null
                          and (i.indkey::int2[])[0:pg_catalog.cardinality(fk.keys) - 1] @> fk.keys
                          and (i.indkey::int2[])[0:pg_catalog.cardinality(fk.keys) - 1] <@ fk.keys
                    );

                    index_name := left(fk.table_name || '_' || fk.columns_name || '_idx', 63);

                    if exists (select 1 from pg_catalog.pg_class c where c.relname = index_name and c.relnamespace = 'public'::regnamespace) then
                        index_name := left(fk.table_name || '_' || fk.columns_name, 50) || '_' || left(pg_catalog.md5(fk.target || ':' || fk.columns_sql), 8) || '_idx';
                    end if;

                    begin
                        execute pg_catalog.format('create index if not exists %I on %s (%s)', index_name, fk.target, fk.columns_sql);
                    exception when insufficient_privilege then
                        raise warning 'fk index: % (%) left without an index on %: the connection role does not own the table', fk.target, fk.constraint_name, fk.columns_sql;
                    end;
                end loop;

                select count(*) into remaining
                from pg_catalog.pg_constraint con
                join pg_catalog.pg_class t on t.oid = con.conrelid
                join pg_catalog.pg_namespace n on n.oid = t.relnamespace
                where con.contype = 'f' and n.nspname = 'public'
                  and not exists (
                      select 1 from pg_catalog.pg_index i
                      where i.indrelid = con.conrelid
                        and i.indisvalid
                        and i.indpred is null
                        and (i.indkey::int2[])[0:pg_catalog.cardinality(con.conkey) - 1] @> con.conkey
                        and (i.indkey::int2[])[0:pg_catalog.cardinality(con.conkey) - 1] <@ con.conkey
                  );

                if remaining > 0 then
                    raise warning 'fk index: % foreign key(s) of schema public still have no index (Studio > Advisor lists them)', remaining;
                end if;
            end
            $$;
            SQL);
    }

    public function down(): void {}
};
