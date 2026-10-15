<?php

namespace SupabaseLaravel\Auth\Support;

use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Support\Facades\Auth;

/**
 * The user provider the package authenticates against: the one of the first
 * Sanctum session guard (`sanctum.guard`), overridable through
 * `supabase-auth.user_provider`. Never the "default" guard, which middleware
 * such as `auth:sanctum` rewrites at run time (shouldUse).
 */
class Users
{
    public static function providerName(): string
    {
        $configured = config('supabase-auth.user_provider');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        foreach ((array) config('sanctum.guard', ['web']) as $guard) {
            $provider = config("auth.guards.{$guard}.provider");
            if (is_string($provider) && $provider !== '') {
                return $provider;
            }
        }

        return 'users';
    }

    public static function provider(): UserProvider
    {
        return Auth::createUserProvider(self::providerName());
    }
}
