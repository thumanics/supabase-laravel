<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Extensions installed in `public`: their functions and types are served
 * and listed with the application tables.
 */
final class ExtensionInPublicRule extends BaseRule
{
    public function id(): string
    {
        return 'extension_in_public';
    }

    public function category(): string
    {
        return self::SECURITY;
    }

    public function run(): array
    {
        $rows = $this->rows(<<<'SQL'
            select e.extname as name, e.extrelocatable as relocatable
            from pg_extension e
            join pg_namespace n on n.oid = e.extnamespace
            where n.nspname = 'public'
            order by e.extname
            SQL);

        return array_map(function (object $row): Finding {
            $name = $this->quote($row->name);
            $fix = (bool) $row->relocatable
                ? "create schema if not exists extensions;\nalter extension {$name} set schema extensions;"
                : "-- {$row->name} cannot be moved: drop it and create it again in another schema.\ncreate schema if not exists extensions;\n-- drop extension {$name};\n-- create extension {$name} with schema extensions;";

            return new Finding(Finding::WARNING, $row->name, ['extension' => $row->name, 'relocatable' => (bool) $row->relocatable], $fix);
        }, $rows);
    }
}
