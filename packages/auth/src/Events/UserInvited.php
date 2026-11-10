<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An invitation link was issued for `$user` (a fresh unconfirmed account,
 * or an account invited again).
 */
class UserInvited
{
    use Dispatchable;

    public function __construct(
        public Authenticatable $user,
        public string $url,
        public ?Authenticatable $by,
        public bool $reinvited,
    ) {}
}
