<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Base of the Supabase "verification attempt" hooks: a listener can refuse
 * the attempt even when the credential was valid (e.g. a risk engine).
 */
abstract class VerificationAttempt
{
    use Dispatchable;

    public ?string $rejection = null;

    public function __construct(
        public ?Authenticatable $user,
        public bool $valid,
    ) {}

    public function reject(string $message = 'Rejected'): static
    {
        $this->rejection = $message;

        return $this;
    }

    public function rejected(): bool
    {
        return $this->rejection !== null;
    }
}
