<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\PlatformSession;
use App\Platform\Console\PlatformAuth;
use App\Projects\Project;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may call the platform management API: a platform key
 * (`Authorization: Bearer sl_plk_…`, AuthenticatePlatformKey) or the console
 * session of a platform administrator (host-only cookie). Runs behind
 * EnsurePlatformConsole: on the console host only.
 *
 * - A request with an `Authorization` header is a key request and nothing
 *   else: its cookie is never looked at.
 * - A session request that changes something must carry the CSRF token of
 *   the session (`X-Console-Csrf`) and, when the browser says where it comes
 *   from, come from the console host itself.
 * - `X-Project-Ref` is honoured here and nowhere else, for a signed-in
 *   administrator only: with a key it is refused, without a session the
 *   request is a 401 like any other.
 *
 * No guard of the application is involved: a user of a project, whatever its
 * role, its session or its tokens, is nobody here.
 */
class AuthenticatePlatform
{
    public const SESSION = 'platform_session';

    public const PROJECT = 'platform_header_project';

    public const CSRF_HEADER = 'X-Console-Csrf';

    public function __construct(
        private readonly AuthenticatePlatformKey $keys,
        private readonly PlatformAuth $auth,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $cookie = $request->cookies->get(self::cookieName());

        if ($request->headers->has('Authorization') || ! is_string($cookie) || $cookie === '') {
            if ($request->headers->has(ResolveProject::HEADER) && $request->headers->has('Authorization')) {
                return $this->refuse(403, 'project_header_refused', 'The X-Project-Ref header needs the session of a platform administrator.');
            }

            // No session: the key path decides, 401 (and its failure limiter) included.
            return $this->keys->handle($request, $next);
        }

        $session = $this->auth->resolve($cookie);

        if ($session === null) {
            return $this->keys->handle($request, $next);
        }

        if (! self::sameOrigin($request)) {
            return $this->refuse(403, 'origin_refused', 'This request does not come from the console.');
        }

        if (! $request->isMethodSafe() && ! $this->auth->csrfMatches($session, $request->headers->get(self::CSRF_HEADER))) {
            return $this->refuse(403, 'csrf_mismatch', 'The CSRF token of the console session is missing or wrong.');
        }

        $limiter = 'platform-console-session|'.$session->id;

        if (RateLimiter::tooManyAttempts($limiter, max(1, (int) config('projects.console.rate_limit', 300)))) {
            return response()->json(['error' => 'too_many_requests', 'message' => 'Too many requests.'], 429, [
                'Retry-After' => (string) RateLimiter::availableIn($limiter),
            ]);
        }

        RateLimiter::hit($limiter, 60);

        $request->attributes->set(self::SESSION, $session);

        if ($request->headers->has(ResolveProject::HEADER)) {
            $ref = (string) $request->headers->get(ResolveProject::HEADER);
            $project = Project::isValidRef($ref) ? PlatformProject::query()->where('ref', $ref)->first() : null;

            if ($project === null) {
                return $this->refuse(404, 'project_not_found', 'No such project.');
            }

            $request->attributes->set(self::PROJECT, $project);
        }

        return $next($request);
    }

    public static function cookieName(): string
    {
        return (string) config('projects.console.cookie', 'sl_console');
    }

    public static function sessionOf(Request $request): ?PlatformSession
    {
        $session = $request->attributes->get(self::SESSION);

        return $session instanceof PlatformSession ? $session : null;
    }

    /** The project a signed-in administrator named with `X-Project-Ref`. */
    public static function projectOf(Request $request): ?PlatformProject
    {
        $project = $request->attributes->get(self::PROJECT);

        return $project instanceof PlatformProject ? $project : null;
    }

    /** Who asks, as written in `project_operations.requested_by`. */
    public static function actor(Request $request): ?string
    {
        $session = self::sessionOf($request);

        if ($session !== null) {
            return 'platform_user:'.$session->platform_user_id;
        }

        $key = AuthenticatePlatformKey::keyOf($request);

        return $key === null ? null : 'platform_key:'.$key->prefix;
    }

    /**
     * A browser names the origin of a cross-site request: when it does, it
     * must be the host of this very request (the console).
     */
    public static function sameOrigin(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        if (! is_string($origin) || $origin === '') {
            return true;
        }

        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);

        return is_string($host) && strtolower($host) === strtolower($request->getHost())
            && ($port === null || $port === false || (int) $port === (int) $request->getPort());
    }

    private function refuse(int $status, string $code, string $message): Response
    {
        return response()->json(['error' => $code, 'message' => $message], $status);
    }
}
