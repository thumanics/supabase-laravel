<?php

namespace SupabaseLaravel\Auth\Support;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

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

    /**
     * The account of an e-mail address, whatever its case (PostgreSQL
     * compares `users.email` with the case).
     */
    public static function findByEmail(string $email): ?Authenticatable
    {
        $email = Str::lower(trim($email));
        if ($email === '') {
            return null;
        }

        $provider = self::provider();

        if (! $provider instanceof EloquentUserProvider) {
            return $provider->retrieveByCredentials(['email' => $email]);
        }

        $user = $provider->createModel()->newQuery()->whereRaw('lower(email) = ?', [$email])->first();

        return $user instanceof Authenticatable ? $user : null;
    }
}
