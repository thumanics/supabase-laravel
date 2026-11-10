<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Schema;

/**
 * One row of pg_policies for a table (CREATE POLICY as PostgreSQL stores it).
 *
 * Source: https://www.postgresql.org/docs/current/view-pg-policies.html
 */
final class TablePolicy
{
    /**
     * @param  string  $command  `ALL`, `SELECT`, `INSERT`, `UPDATE` or `DELETE`
     * @param  list<string>  $roles  database roles the policy applies to (`public` when every role)
     * @param  string|null  $using  USING expression (null for an INSERT policy)
     * @param  string|null  $check  WITH CHECK expression
     */
    public function __construct(
        public readonly string $name,
        public readonly string $command,
        public readonly bool $permissive,
        public readonly array $roles,
        public readonly ?string $using,
        public readonly ?string $check,
    ) {}
}
