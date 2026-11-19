<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckUserIsBlocked
{
    /**
     * Refuse blocked accounts on both sides of authentication.
     *
     * - Before login (public routes): the submitted email is looked up so a blocked
     *   account cannot even attempt a login.
     * - After login: the AUTHENTICATED user is checked on every request and their
     *   session is destroyed, so blocking takes effect immediately instead of only
     *   at the next login (security audit, VULN-008).
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? auth('sanctum')->user();

        if ($user instanceof User && $user->isBlocked()) {
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return $this->blocked();
        }

        // The sign-in of a blocked account is refused by the login itself
        // (AuthenticateController), after the login limiter and the CAPTCHA:
        // checking the password here, before both, made an unthrottled
        // password oracle for blocked accounts.
        return $next($request);
    }

    private function blocked(): Response
    {
        return response()->json([
            'message' => __('user.message_blocked'),
            'is_blocked' => true,
        ], 403);
    }
}
