<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Foundation\Events\Dispatchable;
use SupabaseLaravel\Auth\Models\MfaFactor;

class FactorUnenrolled
{
    use Dispatchable;

    public function __construct(
        public MfaFactor $factor,
    ) {}
}
