<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Carbon;

/**
 * An administrator banned the account until `$until`: its device sessions
 * are already revoked, the application closes what it owns (API tokens,
 * realtime connections).
 */
class UserBanned
{
    use Dispatchable;

    public function __construct(
        public Authenticatable $user,
        public Carbon $until,
        public ?Authenticatable $by,
    ) {}
}
