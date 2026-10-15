<?php

namespace SupabaseLaravel\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Auth\Models\MfaFactor;

/**
 * Mirror of the Supabase "MFA verification attempt" hook.
 */
class MfaVerificationAttempt extends VerificationAttempt
{
    public function __construct(
        ?Authenticatable $user,
        bool $valid,
        public MfaFactor $factor,
    ) {
        parent::__construct($user, $valid);
    }
}
