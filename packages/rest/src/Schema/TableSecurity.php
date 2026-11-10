<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Schema;

/**
 * Row Level Security of a table: whether it is enabled (and forced on the
 * owner) and its policies, as the Table Editor of Supabase Studio shows
 * them (https://supabase.com/docs/guides/database/postgres/row-level-security).
 */
final class TableSecurity
{
    /**
     * @param  string  $name  name in the URL (/rest/v1/{name})
     * @param  string  $table  database table of the model
     * @param  list<TablePolicy>  $policies  sorted by name
     */
    public function __construct(
        public readonly string $name,
        public readonly string $table,
        public readonly bool $enabled,
        public readonly bool $forced,
        public readonly array $policies,
    ) {}
}
