<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Foreign keys whose columns no index starts with: deleting or updating a
 * parent row scans the whole child table, and so does every join on it.
 */
final class ForeignKeyWithoutIndexRule extends BaseRule
{
    public function id(): string
    {
        return 'fk_without_index';
    }

    public function category(): string
    {
        return self::PERFORMANCE;
    }

    public function run(): array
    {
        $system = self::SYSTEM_SCHEMAS_SQL;

        $rows = $this->rows(<<<SQL
            select n.nspname as schema, t.relname as "table", con.conname as fk,
                   (select string_agg(quote_ident(a.attname), ', ' order by array_position(con.conkey, a.attnum))
                      from pg_attribute a where a.attrelid = con.conrelid and a.attnum = any(con.conkey)) as columns_sql,
                   (select string_agg(a.attname, '_' order by array_position(con.conkey, a.attnum))
                      from pg_attribute a where a.attrelid = con.conrelid and a.attnum = any(con.conkey)) as columns_name,
                   (select string_agg(a.attname, ', ' order by array_position(con.conkey, a.attnum))
                      from pg_attribute a where a.attrelid = con.conrelid and a.attnum = any(con.conkey)) as columns_text
            from pg_constraint con
            join pg_class t on t.oid = con.conrelid
            join pg_namespace n on n.oid = t.relnamespace
            where con.contype = 'f'
              and $system
              and not exists (
                  select 1 from pg_index i
                  where i.indrelid = con.conrelid
                    and i.indisvalid
                    and i.indpred is null
                    and (i.indkey::int2[])[0:cardinality(con.conkey) - 1] @> con.conkey
                    and (i.indkey::int2[])[0:cardinality(con.conkey) - 1] <@ con.conkey
              )
            order by n.nspname, t.relname, con.conname
            SQL);

        return array_map(function (object $row): Finding {
            $name = substr($row->table.'_'.$row->columns_name.'_idx', 0, 63);

            return new Finding(
                Finding::WARNING,
                $row->schema.'.'.$row->table.'#'.$row->fk,
                ['schema' => $row->schema, 'table' => $row->table, 'constraint' => $row->fk, 'columns' => $row->columns_text],
                'create index concurrently if not exists '.$this->quote($name).' on '.$this->qualified($row->schema, $row->table).' ('.$row->columns_sql.');',
            );
        }, $rows);
    }
}
