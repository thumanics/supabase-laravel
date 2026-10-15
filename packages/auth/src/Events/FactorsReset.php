<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;

class FactorsReset
{
    use Dispatchable;

    public function __construct(
        public Authenticatable $user,
        public ?Authenticatable $by,
    ) {}
}
