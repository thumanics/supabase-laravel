<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Realtime\Publications\Publication;

/**
 * Whether a user may join private-realtime.{table}: for a `table`
 * visibility publication that is the only check, every change then reaches
 * them; for a `row` one it only records the subscription, each change is
 * still checked row by row.
 */
interface TableAccessAuthorizer
{
    public function canSubscribe(Authenticatable $user, Publication $publication): bool;
}
