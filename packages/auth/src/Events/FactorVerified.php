<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Foundation\Events\Dispatchable;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\MfaFactor;

class FactorVerified
{
    use Dispatchable;

    public function __construct(
        public MfaFactor $factor,
        public ?AuthSession $session,
    ) {}
}
