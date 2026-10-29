<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use SupabaseLaravel\Webhooks\Support\UrlPolicy;

/**
 * Validation rule wrapping UrlPolicy (https required, no private address).
 */
class WebhookUrl implements ValidationRule
{
    public function __construct(protected UrlPolicy $policy) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('The :attribute must be a string.');

            return;
        }

        $reason = $this->policy->reject($value);

        if ($reason !== null) {
            $fail($reason);
        }
    }
}
