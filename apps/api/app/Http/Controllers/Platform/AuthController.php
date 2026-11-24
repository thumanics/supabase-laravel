<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Http\Middleware\AuthenticatePlatform;
use App\Models\Platform\PlatformSession;
use App\Platform\Console\PlatformAuth;
use App\Platform\Console\PlatformAuthFailure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Sign-in of the platform administrators on the console host:
 * password (`login`), then the authenticator code (`totp`), always. The
 * session lives in a host-only, HttpOnly, SameSite=Strict cookie limited to
 * `/platform/v1`; the CSRF token every change must carry comes back in the
 * body (`csrf_token`).
 */
class AuthController extends PlatformController
{
    public function login(Request $request, PlatformAuth $auth): JsonResponse
    {
        if (($refused = $this->refused($request)) !== null) {
            return $refused;
        }

        if (($limited = $this->limited($request)) !== null) {
            return $limited;
        }

        $input = $this->validated($request, [
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
        ]);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        try {
            $result = $auth->attempt((string) $input['email'], (string) $input['password'], $request->ip(), $request->userAgent());
        } catch (PlatformAuthFailure $e) {
            return $this->failure($e);
        }

        return response()->json(['data' => [
            'challenge' => $result['challenge'],
            'enrollment' => $result['enrollment'],
        ]]);
    }

    public function totp(Request $request, PlatformAuth $auth): JsonResponse
    {
        if (($refused = $this->refused($request)) !== null) {
            return $refused;
        }

        if (($limited = $this->limited($request)) !== null) {
            return $limited;
        }

        $input = $this->validated($request, [
            'challenge' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:12'],
        ]);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        try {
            $result = $auth->verifyTotp((string) $input['challenge'], (string) $input['code'], $request->ip(), $request->userAgent());
        } catch (PlatformAuthFailure $e) {
            return $this->failure($e);
        }

        return response()
            ->json(['data' => $this->present($result['session'], $auth)])
            ->withCookie($this->cookie($request, $result['token'], $result['session']->expires_at->getTimestamp()));
    }

    /**
     * Who is signed in (and the CSRF token again, for a reloaded console).
     * Not behind the API authentication: an anonymous console asks this first.
     */
    public function me(Request $request, PlatformAuth $auth): JsonResponse
    {
        $cookie = $request->cookies->get(AuthenticatePlatform::cookieName());
        $session = $auth->resolve(is_string($cookie) ? $cookie : null);

        if ($session === null) {
            return $this->error(401, 'unauthenticated', 'Not signed in.');
        }

        return response()->json(['data' => $this->present($session, $auth)]);
    }

    public function reauthenticate(Request $request, PlatformAuth $auth): JsonResponse
    {
        $session = AuthenticatePlatform::sessionOf($request);

        if ($session === null) {
            return $this->error(400, 'session_required', 'Only a console session is re-authenticated.');
        }

        $input = $this->validated($request, [
            'password' => ['required', 'string', 'max:1024'],
            'code' => ['required', 'string', 'max:12'],
        ]);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        try {
            $auth->reauthenticate($session, (string) $input['password'], (string) $input['code']);
        } catch (PlatformAuthFailure $e) {
            return $this->failure($e);
        }

        return response()->json(['data' => $this->present($session, $auth)]);
    }

    public function logout(Request $request, PlatformAuth $auth): JsonResponse
    {
        $session = AuthenticatePlatform::sessionOf($request);

        if ($session !== null) {
            $auth->logout($session);
        }

        return response()->json(['data' => ['signed_out' => true]])->withCookie($this->cookie($request, '', 1));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PlatformSession $session, PlatformAuth $auth): array
    {
        return [
            'user' => ['id' => $session->user?->id, 'email' => $session->user?->email, 'name' => $session->user?->name],
            'csrf_token' => $auth->csrfToken($session),
            'recently_authenticated' => $auth->recentlyAuthenticated($session),
            'expires_at' => $session->expires_at->toIso8601String(),
        ];
    }

    /**
     * Host-only (no Domain attribute), never readable by scripts, never sent
     * by another site, and for this API only.
     */
    private function cookie(Request $request, string $value, int $expires): Cookie
    {
        return new Cookie(AuthenticatePlatform::cookieName(), $value, $expires, '/platform/v1', null, $request->isSecure(), true, false, Cookie::SAMESITE_STRICT);
    }

    /**
     * Against login CSRF (another site signing the browser in to an account
     * of its own): a JSON body, which a cross-site form cannot send without a
     * preflight, and the console itself as origin when the browser names one.
     */
    private function refused(Request $request): ?JsonResponse
    {
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));

        if ($type !== 'application/json') {
            return $this->error(415, 'json_required', 'This request must be sent as application/json.');
        }

        if (! AuthenticatePlatform::sameOrigin($request)) {
            return $this->error(403, 'origin_refused', 'This request does not come from the console.');
        }

        return null;
    }

    /** Sign-in attempts per address, whatever the account. */
    private function limited(Request $request): ?JsonResponse
    {
        $key = 'platform-console-login|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('projects.console.login_rate_limit', 10)))) {
            return response()->json(['error' => 'too_many_attempts', 'message' => 'Too many attempts.'], 429, [
                'Retry-After' => (string) RateLimiter::availableIn($key),
            ]);
        }

        RateLimiter::hit($key, 60);

        return null;
    }

    private function failure(PlatformAuthFailure $e): JsonResponse
    {
        return $this->error($e->status(), $e->reason, match ($e->reason) {
            'account_locked' => 'This account is locked after too many failures. Try again later.',
            'invalid_code' => 'The code is not valid.',
            'invalid_challenge' => 'The sign-in has expired, start again.',
            default => 'These credentials do not match.',
        });
    }
}
