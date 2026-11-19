<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * SECURITY DEFINER functions that do not fix their search_path: a caller
 * can put its own objects first in the path and run code as the owner.
 */
final class SecurityDefinerRule extends BaseRule
{
    public function id(): string
    {
        return 'security_definer_search_path';
    }

    public function category(): string
    {
        return self::SECURITY;
    }

    public function run(): array
    {
        $system = self::SYSTEM_SCHEMAS_SQL;

        $rows = $this->rows(<<<SQL
            select n.nspname as schema, p.proname as name, pg_get_function_identity_arguments(p.oid) as args
            from pg_proc p
            join pg_namespace n on n.oid = p.pronamespace
            where p.prosecdef
              and $system
              and not exists (select 1 from unnest(coalesce(p.proconfig, '{}'::text[])) as setting where setting like 'search\_path=%')
              and not exists (select 1 from pg_depend d where d.classid = 'pg_proc'::regclass and d.objid = p.oid and d.deptype = 'e')
            order by n.nspname, p.proname
            SQL);

        return array_map(function (object $row): Finding {
            $signature = $this->qualified($row->schema, $row->name).'('.$row->args.')';

            return new Finding(
                Finding::WARNING,
                $row->schema.'.'.$row->name.'('.$row->args.')',
                ['schema' => $row->schema, 'function' => $row->name, 'arguments' => $row->args],
                "alter function {$signature} set search_path = '';",
            );
        }, $rows);
    }
}
