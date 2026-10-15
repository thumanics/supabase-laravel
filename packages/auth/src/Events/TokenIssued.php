<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Foundation\Events\Dispatchable;
use SupabaseLaravel\Auth\Models\AuthSession;

class TokenIssued
{
    use Dispatchable;

    public function __construct(
        public AuthSession $session,
        /** @var array<string, mixed> */
        public array $claims,
    ) {}
}
