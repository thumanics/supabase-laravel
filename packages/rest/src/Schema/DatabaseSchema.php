<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Schema;

use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Columns, types, nullability and primary keys of a table, read from
 * PostgreSQL's information_schema (enum labels from pg_enum, which the
 * standard views do not carry). Read once per process, like PostgREST's
 * schema cache.
 *
 * Source: PostgREST builds its OpenAPI output from the same catalog
 * (https://docs.postgrest.org/en/stable/references/api/openapi.html).
 *
 * information_schema only lists what the current role may use: read it as
 * the owner of the tables (the application's own connection), never under
 * the `anon`/`authenticated` roles set by the RLS middleware.
 */
class DatabaseSchema
{
    /** @var array<string, list<Column>> */
    private array $columns = [];

    /**
     * Forgets the columns read so far (another database is about to be served).
     */
    public function flush(): void
    {
        $this->columns = [];
    }

    /**
     * Columns in their declaration order; empty when the table does not
     * exist. `$table` may be schema-qualified (`auth.users`).
     *
     * @return list<Column>
     */
    public function columns(Connection $connection, string $table): array
    {
        return $this->columns[$connection->getName().'.'.$table] ??= $this->read($connection, $table);
    }

    /**
     * @return list<Column>
     */
    private function read(Connection $connection, string $qualifiedTable): array
    {
        if ($connection->getDriverName() !== 'pgsql') {
            throw new RuntimeException("The Data API schema is read from PostgreSQL's information_schema; connection [{$connection->getName()}] uses {$connection->getDriverName()}.");
        }

        [$schema, $table] = str_contains($qualifiedTable, '.')
            ? explode('.', $qualifiedTable, 2)
            : [null, $qualifiedTable];

        $rows = $connection->select(<<<'SQL'
            select c.column_name, c.ordinal_position, c.data_type, c.udt_schema, c.udt_name,
                   c.is_nullable, c.column_default, c.is_identity, c.identity_generation,
                   c.is_generated, c.character_maximum_length
            from information_schema.columns c
            where c.table_schema = coalesce(?::text, current_schema()) and c.table_name = ?
            order by c.ordinal_position
            SQL, [$schema, $table]);

        $primaryKey = array_map(fn (object $row): string => (string) ((array) $row)['column_name'], $connection->select(<<<'SQL'
            select k.column_name
            from information_schema.table_constraints t
            join information_schema.key_column_usage k
              on k.constraint_schema = t.constraint_schema
             and k.constraint_name = t.constraint_name
             and k.table_name = t.table_name
            where t.constraint_type = 'PRIMARY KEY'
              and t.table_schema = coalesce(?::text, current_schema()) and t.table_name = ?
            order by k.ordinal_position
            SQL, [$schema, $table]));

        $columns = [];
        foreach ($rows as $object) {
            $row = (array) $object;
            $isIdentity = $row['is_identity'] === 'YES';
            $columns[] = new Column(
                name: (string) $row['column_name'],
                position: (int) $row['ordinal_position'],
                dataType: (string) $row['data_type'],
                udtName: (string) $row['udt_name'],
                nullable: $row['is_nullable'] === 'YES',
                hasDefault: $row['column_default'] !== null || $isIdentity,
                generated: $row['is_generated'] === 'ALWAYS' || ($isIdentity && $row['identity_generation'] === 'ALWAYS'),
                maxLength: $row['character_maximum_length'] === null ? null : (int) $row['character_maximum_length'],
                primaryKey: in_array($row['column_name'], $primaryKey, true),
                enumValues: $this->enumValues($connection, $row),
                default: $row['column_default'] === null ? null : (string) $row['column_default'],
            );
        }

        return $columns;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function enumValues(Connection $connection, array $row): array
    {
        if (! in_array($row['data_type'], ['USER-DEFINED', 'ARRAY'], true)) {
            return [];
        }

        $type = $row['data_type'] === 'ARRAY' ? ltrim((string) $row['udt_name'], '_') : (string) $row['udt_name'];

        return array_values(array_map(fn (object $label): string => (string) ((array) $label)['enumlabel'], $connection->select(<<<'SQL'
            select e.enumlabel
            from pg_catalog.pg_enum e
            join pg_catalog.pg_type t on t.oid = e.enumtypid
            join pg_catalog.pg_namespace n on n.oid = t.typnamespace
            where n.nspname = ? and t.typname = ?
            order by e.enumsortorder
            SQL, [$row['udt_schema'], $type])));
    }
}
