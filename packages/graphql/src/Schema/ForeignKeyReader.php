<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema;

use Illuminate\Database\Connection;

/**
 * Single-column foreign keys of a PostgreSQL database, read from pg_catalog
 * (the constraints pg_graphql follows to build relationships). Like the
 * Data API's DatabaseSchema, read it as the owner of the tables, never under
 * the roles set by the Row Level Security middleware.
 */
class ForeignKeyReader
{
    /**
     * @return list<ForeignKey>
     */
    public function read(Connection $connection): array
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return [];
        }

        $rows = $connection->select(<<<'SQL'
            select case when ns.nspname = current_schema() then cl.relname else ns.nspname || '.' || cl.relname end as table_name,
                   att.attname as column_name,
                   case when fns.nspname = current_schema() then fcl.relname else fns.nspname || '.' || fcl.relname end as foreign_table,
                   fatt.attname as foreign_column
            from pg_catalog.pg_constraint con
            join pg_catalog.pg_class cl on cl.oid = con.conrelid
            join pg_catalog.pg_namespace ns on ns.oid = cl.relnamespace
            join pg_catalog.pg_class fcl on fcl.oid = con.confrelid
            join pg_catalog.pg_namespace fns on fns.oid = fcl.relnamespace
            join pg_catalog.pg_attribute att on att.attrelid = con.conrelid and att.attnum = con.conkey[1]
            join pg_catalog.pg_attribute fatt on fatt.attrelid = con.confrelid and fatt.attnum = con.confkey[1]
            where con.contype = 'f' and array_length(con.conkey, 1) = 1
            order by 1, con.conname
            SQL);

        return array_values(array_map(function (object $object): ForeignKey {
            $row = (array) $object;

            return new ForeignKey(
                (string) $row['table_name'],
                (string) $row['column_name'],
                (string) $row['foreign_table'],
                (string) $row['foreign_column'],
            );
        }, $rows));
    }
}
