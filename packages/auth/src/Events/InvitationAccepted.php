<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;

class InvitationAccepted
{
    use Dispatchable;

    public function __construct(public Authenticatable $user) {}
}
