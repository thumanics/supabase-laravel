<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Studio\PlatformFeatures;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Route middleware `feature:<key>`: the route answers 404 while the platform
 * brick is off (Studio > Modules de la plateforme). Evaluated on every
 * request, after the `api` group applied the stored settings: no restart.
 */
class EnsureFeatureEnabled
{
    public function __construct(private readonly PlatformFeatures $features) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! $this->features->enabled($feature)) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
