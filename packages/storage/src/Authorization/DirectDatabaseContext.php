<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Authorization;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Storage\Contracts\DatabaseContext;

/**
 * Policy mode: no database role switching, callbacks run on the connection
 * as it is (the Laravel policies have already decided).
 */
class DirectDatabaseContext implements DatabaseContext
{
    public function asService(Closure $callback): mixed
    {
        return $callback();
    }

    public function asUser(Authenticatable $user, Closure $callback): mixed
    {
        return $callback();
    }
}
