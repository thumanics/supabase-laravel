<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;

class MagicLinkRequested
{
    use Dispatchable;

    public function __construct(
        public Authenticatable $user,
        public string $url,
    ) {}
}
