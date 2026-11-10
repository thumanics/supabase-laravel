<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `auth.signup`, for the sign-up route of the application: refuses
 * the request (403 `signup_disabled`) when an administrator turned "Allow
 * new users to sign up" off
 * (https://supabase.com/docs/guides/auth/general-configuration; GoTrue
 * answers `signup_disabled` as well). Accounts created by an administrator
 * are not concerned.
 */
class EnsureSignupEnabled
{
    public function __construct(private readonly AuthSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->settings->signupEnabled()) {
            return $next($request);
        }

        return response()->json([
            'message' => 'Sign-ups are disabled.',
            'code' => 'signup_disabled',
        ], 403);
    }
}
