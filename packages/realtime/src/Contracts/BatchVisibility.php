<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A Visibility that can answer for many rows of a table at once: a burst of
 * changes then costs one check per subscriber instead of one per subscriber
 * and per change.
 */
interface BatchVisibility
{
    /**
     * The values of `$column` (the primary key), among `$values`, of the rows
     * the account may read now; null when the check could not be made (the
     * caller then asks row by row).
     *
     * @param  list<int|string>  $values
     * @return list<string>|null
     */
    public function visibleKeys(Authenticatable $user, string $table, string $column, array $values): ?array;
}
