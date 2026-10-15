<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;
use SupabaseLaravel\Auth\Models\AuthSession;

/**
 * Mirror of the Supabase "custom access token" hook: listeners may add or
 * change claims before the token is signed.
 */
class CustomizingAccessToken
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $claims
     */
    public function __construct(
        public Authenticatable $user,
        public AuthSession $session,
        public array $claims,
    ) {}

    public function set(string $claim, mixed $value): static
    {
        $this->claims[$claim] = $value;

        return $this;
    }
}
