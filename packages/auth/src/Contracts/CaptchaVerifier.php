<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Contracts;

use SupabaseLaravel\Auth\Exceptions\CaptchaUnavailable;

/**
 * Checks the token a browser sends with a public form (header
 * `X-Captcha-Token` or field `captcha_token`). One implementation per
 * provider (`pow`, `turnstile`, `hcaptcha`), chosen by CaptchaManager.
 */
interface CaptchaVerifier
{
    /**
     * True when the token proves a person (or at least a browser that did
     * the work) filled the form; false when it is wrong, expired or spent.
     *
     * @throws CaptchaUnavailable when the provider could not answer
     */
    public function verify(string $token, ?string $ip = null): bool;
}
