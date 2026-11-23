<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectResolver;
use App\Projects\RegistryDatabase;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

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
 * to no project. The `X-Project-Ref` header is not honoured (it would need an
 * authenticated platform administrator, step 10 of the plan): a request that
 * carries it is refused, so that no client relies on it.
 */
class ResolveProject
{
    public const HEADER = 'X-Project-Ref';

    private const ENTERED = 'project.entered';

    /** Set on a request this middleware let through as one for the console host. */
    public const CONSOLE = 'project.console';

    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectResolver $resolver,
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

        if ($request->headers->has(self::HEADER)) {
            return $this->refuse(403, 'project_header_refused');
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

        return $next($request);
    }

    /**
     * After the response is sent: a process that serves several requests
     * (Octane, tests) starts the next one from the installation itself.
     */
    public function terminate(Request $request, Response $response): void
    {
        if ($request->attributes->get(self::ENTERED) === true) {
            $request->attributes->remove(self::ENTERED);
            $this->context->leave();
        }
    }

    private function refuse(int $status, string $code): JsonResponse
    {
        return response()->json(['message' => __('projects.'.$code), 'code' => $code], $status);
    }
}
