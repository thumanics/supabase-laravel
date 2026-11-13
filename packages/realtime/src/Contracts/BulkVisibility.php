<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A Visibility that answers for many rows AND many subscribers at once: a
 * batch of changes then costs one round trip per table, whatever the
 * number of subscribers.
 */
interface BulkVisibility
{
    /**
     * For each account (keyed by its id), the values of `$column` among
     * `$values` of the rows it may read now; null when the check could not
     * be made (the caller then asks subscriber by subscriber).
     *
     * @param  array<int|string, Authenticatable>  $users
     * @param  list<int|string>  $values
     * @return array<string, list<string>>|null
     */
    public function visibleKeysByUser(array $users, string $table, string $column, array $values): ?array;
}
