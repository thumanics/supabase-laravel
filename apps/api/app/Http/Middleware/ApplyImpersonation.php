<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Impersonation;
use App\Models\User;
use App\Services\Impersonation\ImpersonationDenyList;
use App\Services\Impersonation\ImpersonationManager;
use App\Services\SecondFactorSession;
use Closure;
use Illuminate\Auth\RequestGuard;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Support\AccountBan;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the request as the account an administrator views (see
 * ImpersonationManager for the design).
 *
 * Placed in the `api` group AFTER the session pipeline of Sanctum and the
 * session check of packages/auth (both judge the administrator, the real
 * credential), and before the route middleware. Per request, in this order:
 *
 *  - the session marker must point at a row that belongs to the signed-in
 *    administrator (still an administrator, second factor satisfied), else it
 *    is dropped;
 *  - an expired row is closed server-side: the request is refused (403
 *    `impersonation_expired`), except the calls that only read the state or end it;
 *  - an account that became blocked or banned ends the session, the request
 *    then runs as the administrator;
 *  - nesting and the deny list are refused (ImpersonationDenyList); a logout ends
 *    the impersonation first, so the target's remember token is never cycled;
 *  - otherwise the user of the `api` and `sanctum` guards and of the request is
 *    the target, and put back after the response, so the session stamp of
 *    Sanctum keeps the administrator's.
 */
class ApplyImpersonation
{
    public function __construct(private readonly AuthFactory $auth, private readonly ImpersonationManager $manager) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->manager->clear();

        if (! $request->hasSession() || ! $request->session()->has(ImpersonationManager::SESSION_KEY)) {
            return $next($request);
        }

        $admin = $this->auth->guard('sanctum')->user();
        $record = $this->manager->recordOfSession($request);

        if (! $admin instanceof User || $record === null || $record->ended_at !== null
            || (int) $record->admin_id !== (int) $admin->getKey() || ! $admin->hasRole('admin')) {
            $request->session()->forget(ImpersonationManager::SESSION_KEY);
            if ($record !== null && $admin instanceof User && (int) $record->admin_id === (int) $admin->getKey() && $record->ended_at === null) {
                $this->manager->end($request, 'invalid', $record);
            }

            return $next($request);
        }

        if (SecondFactorSession::isPending($request, $admin)) {
            return $next($request);
        }

        $endsIt = $request->is('api/studio/impersonation') && $request->isMethod('DELETE');

        if ($record->expires_at->isPast()) {
            $this->manager->end($request, 'expired', $record);

            return $endsIt || $request->is('api/authenticate')
                ? $next($request)
                : response()->json(['message' => __('impersonation.expired'), 'impersonation_expired' => true], 403);
        }

        $target = $record->user;

        if (! $target instanceof User || $target->isBlocked() || AccountBan::isBanned($target)) {
            $this->manager->end($request, 'target_unavailable', $record);

            return $next($request);
        }

        if ($request->is('api/logout')) {
            $this->manager->end($request, 'logout', $record);

            return $next($request);
        }

        if ($request->is('api/studio/impersonation') && $request->isMethod('POST')) {
            return response()->json(['message' => __('impersonation.nested'), 'impersonation_nested' => true], 409);
        }

        if (ImpersonationDenyList::refuses($request)) {
            return response()->json(['message' => __('impersonation.denied'), 'impersonation_forbidden' => true, 'impersonation_denied' => true], 403);
        }

        $aal = $request->attributes->get('auth.aal');
        $mfaRequired = $request->attributes->get('auth.mfa_required');

        $this->swap($request, $target);
        $request->attributes->set('auth.aal', 'aal2');
        $request->attributes->set('auth.mfa_required', false);
        $this->manager->actAs($admin, $record);
        $record->setRelation('user', $target);

        try {
            return $next($request);
        } finally {
            $this->swap($request, $admin);
            $request->attributes->set('auth.aal', $aal);
            $request->attributes->set('auth.mfa_required', $mfaRequired);
            $this->manager->clear();
        }
    }

    /**
     * The target stands in for the administrator on both session guards and on
     * the request.
     */
    private function swap(Request $request, User $user): void
    {
        foreach (['api', 'sanctum'] as $name) {
            $guard = $this->auth->guard($name);
            if ($guard instanceof SessionGuard || $guard instanceof RequestGuard) {
                $guard->setUser($user);
            }
        }

        $request->setUserResolver(static fn (): User => $user);
    }
}
