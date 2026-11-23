<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Mirror of the Supabase "before user created" hook: fired before the
 * package creates an account by itself (just-in-time account of a single
 * sign-on). A listener may refuse the creation with a message for the person.
 */
class CreatingUser
{
    use Dispatchable;

    public ?string $refusal = null;

    /**
     * @param  array<string, mixed>  $attributes  what is known of the account (never a password)
     */
    public function __construct(
        public readonly string $email,
        public readonly string $provider,
        public readonly array $attributes = [],
    ) {}

    public function refuse(string $message): static
    {
        $this->refusal = $message;

        return $this;
    }
}
