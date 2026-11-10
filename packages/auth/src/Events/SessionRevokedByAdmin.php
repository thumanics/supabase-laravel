<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An administrator revoked `$count` device session(s) of `$user`.
 */
class SessionRevokedByAdmin
{
    use Dispatchable;

    public function __construct(
        public Authenticatable $user,
        public int $count,
        public ?Authenticatable $by,
    ) {}
}
