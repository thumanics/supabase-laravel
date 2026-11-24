<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectResolver;
use App\Projects\RegistryDatabase;
use Closure;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use WeakMap;

/**
 * First middleware of the stack, before HandleCors: the host of the request
 * selects the project and ProjectContext points the process at it (database,
 * cache and session prefixes, disks, CORS origins, Sanctum stateful domains,
 * token issuer, settings), so that everything after serves that project only.
 *
 * Single mode (PROJECTS_MODE, the default): does nothing, reads nothing.
 *
 * Registry mode: unknown host 404, suspended project 503 `project_suspended`,
 * project being created 503 `project_provisioning`. The console host belongs
 * to no project. The `X-Project-Ref` header is refused on every host of a
 * project. On the console host it is left undecided here: the platform API
 * honours it for a signed-in platform administrator only
 * (AuthenticatePlatform), and nothing else is served there.
 */
class ResolveProject
{
    public const HEADER = 'X-Project-Ref';

    private const ENTERED = 'project.entered';

    private const LEAVING = 'project.leaving';

    /** Set on a request this middleware let through as one for the console host. */
    public const CONSOLE = 'project.console';

    /** @var WeakMap<Closure, true>|null the callbacks that leave a project at the end of a request */
    private static ?WeakMap $leaving = null;

    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectResolver $resolver,
        private readonly Application $app,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->context->isRegistry()) {
            return $next($request);
        }

        if (! app(RegistryDatabase::class)->isSafe()) {
            report(new RuntimeException(RegistryDatabase::refusal()));

            return $this->refuse(503, 'platform_misconfigured');
        }

        try {
            $host = strtolower($request->getHost());
        } catch (Throwable) {
            return $this->refuse(404, 'project_not_found');
        }

        $console = strtolower(trim((string) config('projects.console_host')));
        if ($console !== '' && $host === $console) {
            // The console belongs to no project: only its own paths are served
            // there, never the base project's API (a suspended project 1 would
            // stay reachable through it).
            foreach ((array) config('projects.console_paths', []) as $pattern) {
                if (is_string($pattern) && $request->is($pattern)) {
                    // The ONE decision about the console host: what runs
                    // behind (the platform API) trusts this mark, not a host
                    // it would read again (a forwarded host could differ).
                    $request->attributes->set(self::CONSOLE, true);

                    return $next($request);
                }
            }

            return $this->refuse(404, 'project_not_found');
        }

        // Never on the host of a project: the host alone selects it.
        if ($request->headers->has(self::HEADER)) {
            return $this->refuse(403, 'project_header_refused');
        }

        $project = $this->resolver->forHost($host);

        if ($project === null) {
            return $this->refuse(404, 'project_not_found');
        }

        $blocked = match ($project->status) {
            Project::STATUS_ACTIVE => null,
            Project::STATUS_SUSPENDED => $this->refuse(503, 'project_suspended'),
            Project::STATUS_PROVISIONING => $this->refuse(503, 'project_provisioning'),
            Project::STATUS_FAILED => $this->refuse(503, 'project_unavailable'),
            default => $this->refuse(404, 'project_not_found'),
        };

        if ($blocked !== null) {
            return $blocked;
        }

        $this->context->enter($project);
        $request->attributes->set(self::ENTERED, true);

        try {
            return $next($request);
        } finally {
            $this->leaveAtTheEnd($request);
        }
    }

    /**
     * Safety net only: the project is left by the terminating callback of
     * handle(), which runs after this. If it was never registered, the
     * project is left here rather than kept for the next request.
     */
    public function terminate(Request $request, Response $response): void
    {
        if ($request->attributes->get(self::ENTERED) === true && $request->attributes->get(self::LEAVING) !== true) {
            $this->leave($request);
        }
    }

    /**
     * The project is left once the response is sent AND everything the
     * request deferred to the end has run inside it: the application's
     * terminating callbacks (a code sent by SMS, `dispatch()->afterResponse()`)
     * run after the terminate() of the middleware, in the order they were
     * registered. This one is registered after the request was handled, and
     * steps behind any callback added later, during termination itself.
     */
    private function leaveAtTheEnd(Request $request): void
    {
        $app = $this->app;

        $leave = function () use ($request, $app, &$leave): void {
            if ($request->attributes->get(self::ENTERED) !== true) {
                return;
            }

            if (! self::isLastTerminatingCallback($app, $leave)) {
                $app->terminating($leave);

                return;
            }

            $this->leave($request);
        };

        self::$leaving ??= new WeakMap;
        self::$leaving[$leave] = true;
        $app->terminating($leave);
        $request->attributes->set(self::LEAVING, true);
    }

    /** One-shot: a process that serves several requests starts the next one from the installation itself. */
    private function leave(Request $request): void
    {
        $request->attributes->remove(self::ENTERED);
        $request->attributes->remove(self::LEAVING);
        $this->context->leave();
    }

    /**
     * Is nothing but callbacks of this kind left to run after this one? (Two
     * of them waiting on each other would otherwise step behind one another
     * for ever: a request whose termination never ran, then another.)
     */
    private static function isLastTerminatingCallback(Application $app, Closure $callback): bool
    {
        $ours = self::$leaving ??= new WeakMap;

        return Closure::bind(static function (Application $app, Closure $callback) use ($ours): bool {
            foreach (array_reverse($app->terminatingCallbacks) as $registered) {
                if ($registered === $callback) {
                    return true;
                }

                if (! $registered instanceof Closure || ! isset($ours[$registered])) {
                    return false;
                }
            }

            return true;
        }, null, Application::class)($app, $callback);
    }

    private function refuse(int $status, string $code): JsonResponse
    {
        return response()->json(['message' => __('projects.'.$code), 'code' => $code], $status);
    }
}
