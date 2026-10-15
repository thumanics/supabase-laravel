<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use SupabaseLaravel\Auth\Models\AuthSession;

class SessionStarted
{
    use Dispatchable;

    public function __construct(
        public AuthSession $session,
        public Authenticatable $user,
    ) {}
}
