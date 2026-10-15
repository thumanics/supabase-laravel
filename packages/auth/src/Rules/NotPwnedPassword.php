<?php

namespace SupabaseLaravel\Auth\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use SupabaseLaravel\Auth\Services\Hibp;

/**
 * Refuses a password found in a known breach (HIBP, k-anonymity). Disabled
 * through `supabase-auth.hibp.enabled` (e.g. AUTH_HIBP_ENABLED=false in the
 * test environment, where Http::fake() is used when the rule is exercised).
 */
class NotPwnedPassword implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if (app(Hibp::class)->isCompromised($value)) {
            $fail('supabase-auth::validation.pwned')->translate();
        }
    }
}
