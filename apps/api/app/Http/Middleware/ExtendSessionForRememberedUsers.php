<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

class ExtendSessionForRememberedUsers
{
    /**
     * Name of the marker cookie carrying the per-user session lifetime.
     */
    public const MARKER_COOKIE = 'auth_session_minutes';

    /**
     * Override `session.lifetime` for every request a logged-in user makes, based on a
     * marker cookie set at login (containing the per-user lifetime in minutes).
     *
     * Why: the Sanctum SPA flow authenticates exclusively via the Laravel session
     * cookie (the frontend sends `withCredentials: true`, no Bearer header). The
     * session cookie's Max-Age is set from `config('session.lifetime')` at
     * StartSession time. Without this override the cookie reverts to the .env
     * default, kicking authenticated users out long before the durations stored on
     * the User row (`session_normal`, `session_expiration`) would suggest.
     *
     * Security: the marker is excluded from cookie encryption (see
     * `$middleware->encryptCookies(except: [...])` in bootstrap/app.php) so it can be
     * read here BEFORE StartSession and cookie decryption run. To stop a client from
     * forging or escalating its own session lifetime, the value is HMAC-signed with
     * APP_KEY at login (see signMinutes) and verified here; any unsigned, forged or
     * tampered marker is ignored and the request falls back to the default lifetime.
     * The numeric value is still clamped to `session.extended_lifetime` as defence in
     * depth. The marker is re-queued (re-signed) on every request so it rolls forward
     * with activity.
     *
     * Order requirement: MUST run before StartSession so the SessionManager constructs
     * the handler with the overridden lifetime.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $minutes = $this->resolveLifetimeMinutes($request);

        if ($minutes !== null) {
            config(['session.lifetime' => $minutes]);

            // Queue a refreshed marker cookie BEFORE the request continues. By the
            // time AddQueuedCookiesToResponse (injected by Sanctum's stateful pipeline)
            // runs on the way out, this queued cookie is in the bag and ships on the
            // response, keeping the marker rolling alongside the session itself.
            Cookie::queue(
                self::MARKER_COOKIE,
                self::signMinutes($minutes),
                $minutes,
                '/',
                null,
                (bool) config('session.secure'),
                true,    // httpOnly
                false,   // raw
                'lax'
            );
        }

        return $next($request);
    }

    /**
     * Produce the signed marker value for a lifetime in minutes: "<minutes>|<hmac>".
     * The HMAC binds the value to APP_KEY so it cannot be forged or tampered client-side.
     */
    public static function signMinutes(int $minutes): string
    {
        $payload = (string) $minutes;

        return $payload.'|'.hash_hmac('sha256', $payload, self::signingKey());
    }

    /**
     * Validate a raw marker value and return the lifetime in minutes it encodes, or
     * null if the signature is missing/invalid or the value is not a positive integer.
     */
    public static function readMinutes(?string $raw): ?int
    {
        if ($raw === null || ! str_contains($raw, '|')) {
            return null;
        }

        [$payload, $signature] = explode('|', $raw, 2);

        if (! ctype_digit($payload)) {
            return null;
        }

        $expected = hash_hmac('sha256', $payload, self::signingKey());

        if (! hash_equals($expected, $signature)) {
            return null;
        }

        $value = (int) $payload;

        return $value > 0 ? $value : null;
    }

    /**
     * Resolve the desired session lifetime (in minutes) from the signed marker cookie,
     * or null if the request carries no valid marker. Clamps to the configured max as a
     * second line of defence after signature verification.
     */
    private function resolveLifetimeMinutes(Request $request): ?int
    {
        $minutes = self::readMinutes($request->cookie(self::MARKER_COOKIE));

        if ($minutes === null) {
            return null;
        }

        $max = (int) config('session.extended_lifetime', 25200);

        return min($minutes, $max);
    }

    /**
     * The HMAC key, derived from the application key (decoded when base64-prefixed).
     */
    private static function signingKey(): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            return base64_decode(substr($key, 7));
        }

        return $key;
    }
}
