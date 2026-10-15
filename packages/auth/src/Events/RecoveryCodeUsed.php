<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use SupabaseLaravel\Auth\Models\AuthSession;

class RecoveryCodeUsed
{
    use Dispatchable;

    public function __construct(
        public Authenticatable $user,
        public ?AuthSession $session,
    ) {}
}
