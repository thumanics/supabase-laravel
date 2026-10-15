<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Foundation\Events\Dispatchable;
use SupabaseLaravel\Auth\Models\AuthSession;

class SessionElevated
{
    use Dispatchable;

    public function __construct(
        public AuthSession $session,
        public string $factor,
    ) {}
}
