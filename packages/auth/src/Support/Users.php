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
    /** Column of a soft deletion (GoTrue `auth.users.deleted_at`, AdminUserService). */
    public const DELETED_AT = 'deleted_at';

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
     * compares `users.email` with the case). Never a soft-deleted one.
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

        $user = $provider->createModel()->newQuery()->whereRaw('lower(email) = ?', [$email])->whereNull(self::DELETED_AT)->first();

        return $user instanceof Authenticatable ? $user : null;
    }

    /**
     * The account of an id, unless it was soft-deleted.
     */
    public static function findById(int|string $id): ?Authenticatable
    {
        $user = self::provider()->retrieveById($id);

        return $user === null || self::isDeleted($user) ? null : $user;
    }

    /**
     * Whether the account was soft-deleted (`users.deleted_at`): it never
     * signs in again and the administration no longer finds it.
     */
    public static function isDeleted(Authenticatable $user): bool
    {
        $value = method_exists($user, 'getAttribute') ? $user->getAttribute(self::DELETED_AT) : null;

        return $value !== null && $value !== '';
    }
}
