<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Studio\MaintenanceMode;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Last middleware of the `api` group, after the stateful session pipeline of
 * Sanctum and before every route middleware (so before `auth`): while the
 * maintenance is on (MaintenanceMode, Studio > Modules de la plateforme) a
 * request that does not come from an administrator answers 503
 * `{maintenance: true, message, until}`, with `Retry-After` when an end time
 * is set. Every endpoint of the API is concerned: the application, the Data
 * API (/rest/v1), GraphQL, storage, sync, realtime authorisation.
 *
 * Administrators keep everything. The administrator is read from the Sanctum
 * guard (session cookie, packages/auth JWT or personal token); a caller that
 * cannot be identified is not one. Left alone, so that an administrator can
 * sign in and the front can learn about it: the sign-in endpoints of the
 * administrators, the settings, the health check, the sign-out.
 *
 * HTTP only: artisan commands, queues and the scheduler never pass here.
 */
class EnforceMaintenance
{
    /**
     * Paths (any method) a visitor may reach during the maintenance.
     *
     * @var list<string>
     */
    public const EXEMPT = [
        'api/admin/login',
        'api/authenticate',
        'api/send-otp',
        'api/verify-otp',
        'api/logout',
        'api/health',
        'auth/v1/logout',
        'auth/v1/captcha/challenge',
        'auth/v1/.well-known/jwks.json',
        'auth/v1/passkeys/sign-in',
        'auth/v1/passkeys/sign-in/options',
    ];

    /**
     * Paths read-only visitors may reach.
     *
     * @var list<string>
     */
    public const EXEMPT_READ = ['api/settings'];

    public function __construct(private readonly MaintenanceMode $maintenance) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->maintenance->active() || $this->exempt($request) || $this->isAdministrator($request)) {
            return $next($request);
        }

        $until = $this->maintenance->until();
        $retryAfter = $this->maintenance->retryAfter();

        $response = new JsonResponse([
            'maintenance' => true,
            'message' => $this->maintenance->message(MaintenanceMode::localeOf($request->header('Accept-Language'))),
            'until' => $until?->toIso8601String(),
            // The PostgREST error shape: /rest/v1 and /sync/v1 keep this body as it is.
            'code' => 'maintenance',
            'details' => null,
            'hint' => null,
        ], 503, ['Cache-Control' => 'no-store']);

        if ($retryAfter !== null) {
            $response->headers->set('Retry-After', (string) $retryAfter);
        }

        return $response;
    }

    private function exempt(Request $request): bool
    {
        $path = trim($request->path(), '/');

        if (in_array($path, self::EXEMPT, true)) {
            return true;
        }

        if ($request->isMethodSafe() && in_array($path, self::EXEMPT_READ, true)) {
            return true;
        }

        // An administrator's token client renews its session without any
        // credential of ours to look at.
        return $path === 'auth/v1/token' && $request->query('grant_type') === 'refresh_token';
    }

    private function isAdministrator(Request $request): bool
    {
        try {
            $user = $request->user('sanctum');

            return $user !== null && method_exists($user, 'hasRole') && $user->hasRole('admin');
        } catch (Throwable) {
            return false;
        }
    }
}
