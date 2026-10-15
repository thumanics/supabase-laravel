<?php

namespace App\Services;

use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

/**
 * The SPA's login lives in the Laravel session of the `api` session guard
 * (resolved first by `auth:sanctum`, see config/sanctum.php `guard`).
 *
 * Sanctum's AuthenticateSession middleware (stateful pipeline, every SPA
 * request, public routes included) stamps the logged-in user's password hash
 * in the session (`password_hash_<guard>`) and answers 401 "Unauthenticated."
 * as soon as the stamp no longer matches the user resolved from that session.
 */
class SessionLogin
{
    /**
     * Log the session guard(s) out for this browser before the session is
     * invalidated. Only invalidating the session left the guard's user in
     * memory: AuthenticateSession then stamped that user's password hash into
     * the fresh (anonymous) session, and the next account logging in from the
     * same browser inherited it -> its first request got 401. It also clears
     * the "remember me" cookie, which otherwise logged the user straight back in.
     */
    public static function endOnThisDevice(): void
    {
        foreach (self::sessionGuards() as $guard) {
            $guard->logoutCurrentDevice();
        }
    }

    /**
     * Called by a successful login: what the session may still hold about a
     * previous login (another account's password stamp) must not survive the
     * id regeneration (regenerate() keeps the data). AuthenticateSession stamps
     * the new user again on the next request.
     */
    public static function forgetPreviousLogin(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        foreach (array_keys(self::sessionGuards()) as $name) {
            $request->session()->forget('password_hash_'.$name);
        }
    }

    /**
     * @return array<string, SessionGuard>
     */
    private static function sessionGuards(): array
    {
        $guards = [];
        foreach (Arr::wrap(config('sanctum.guard')) as $name) {
            $guard = Auth::guard($name);
            if ($guard instanceof SessionGuard) {
                $guards[$name] = $guard;
            }
        }

        return $guards;
    }
}
