<?php

namespace SupabaseLaravel\Auth\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Delivery and verification of the e-mail one-time codes used by the
 * `email` factor. The default implementation relies on benbjurstrom/otpz
 * (and on the application's own sender when it defines one).
 */
interface EmailOtpSender
{
    /**
     * Send a code and return its identifier.
     */
    public function send(Authenticatable $user): string;

    public function verify(Authenticatable $user, string $otpId, string $code): bool;
}
