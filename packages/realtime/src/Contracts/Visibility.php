<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * What a user may read, decided by the database: the only place the
 * realtime package meets the rls package. The default implementation
 * re-reads the row under the user's PostgreSQL role and claims, so the RLS
 * policies of the table stay the single source of truth.
 */
interface Visibility
{
    /**
     * Whether the users' role may SELECT from the table at all (on the table,
     * or on some of its columns).
     */
    public function canReadTable(string $table): bool;

    /**
     * Whether this user sees this row under the table's RLS policies.
     *
     * @param  array<string, mixed>  $key  primary key columns of the row
     */
    public function canSeeRow(Authenticatable $user, string $table, array $key): bool;

    /**
     * Columns of the table the users' role may SELECT.
     *
     * @return list<string>
     */
    public function readableColumns(string $table): array;
}
