<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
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

        // Sign-in of a blocked account: said only to who also sends the right
        // password. Answering on the e-mail alone told anybody which accounts
        // exist and are blocked.
        if ($user === null && $request->filled('email') && $request->filled('password')) {
            $candidate = User::where('email', $request->input('email'))->first();

            if ($candidate && $candidate->isBlocked() && Hash::check((string) $request->input('password'), (string) $candidate->password)) {
                return $this->blocked();
            }
        }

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
