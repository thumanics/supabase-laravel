<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines are used during authentication for various
    | messages that we need to display to the user. You are free to modify
    | these language lines according to your application's requirements.
    |
    */

    'failed' => 'These credentials do not match our records.',
    'password' => 'The provided password is incorrect.',
    'throttle' => 'Too many login attempts. Please try again in :seconds seconds.',

    // Login
    'login_failed' => 'The provided credentials do not match our records.',

    // Email verification
    'email_verify_success' => 'Your email has been successfully verified! Your registration is complete.',
    'email_verify_failed' => 'Email verification failed. The link may have expired or is invalid.',
    'account_inscription_success' => 'Registration request submitted successfully! Please check your email to verify your account.',

    // Forgot password: same answer whether or not the account exists
    'reset_link_sent' => 'If an account exists for this address, a password reset link has just been sent to it.',

    // :status of auth.otp_toggle
    'otp_status_enabled' => 'enabled',
    'otp_status_disabled' => 'disabled',

    // In-app notification sent to the user whose account is (un)blocked
    'account_blocked_notice' => 'Your account has been blocked.',
    'account_unblocked_notice' => 'Your account has been unblocked.',

    // CAPTCHA of the public forms (packages/auth, middleware auth.captcha)
    'captcha_required' => 'Please complete the verification.',
    'captcha_invalid' => 'The verification failed or expired. Please try again.',
    'captcha_unavailable' => 'The verification service is unavailable. Please try again later.',

    // Auth hooks (Studio > Hooks d'authentification).
    'hook_rejected' => 'The request was refused.',
    'hook_failed' => 'The service is temporarily unavailable. Please try again later.',

];
