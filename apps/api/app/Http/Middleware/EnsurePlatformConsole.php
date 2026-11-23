<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Projects\ProjectContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The platform management API exists in registry mode, on the console host
 * only. Everywhere else it answers 404, and in single mode it does so without
 * reading the registry (nothing here touches the `platform` connection).
 *
 * The console host is NOT read again here: ResolveProject made that decision
 * (and marked the request) on the very host it resolved projects with, and no
 * project context may be entered. Reading the host a second time could see a
 * forwarded host the resolver did not (a project's host serving this API in
 * that project's context).
 */
class EnsurePlatformConsole
{
    public function __construct(private readonly ProjectContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (config('projects.mode') !== 'registry'
            || $request->attributes->get(ResolveProject::CONSOLE) !== true
            || $this->context->depth() !== 0) {
            return $this->notFound();
        }

        return $next($request);
    }

    private function notFound(): Response
    {
        return response()->json(['error' => 'not_found', 'message' => 'Not found.'], 404);
    }
}
