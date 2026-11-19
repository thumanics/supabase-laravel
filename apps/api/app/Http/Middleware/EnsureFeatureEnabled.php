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
 * brick is off, or reserved to the administrators (state `admins`) and the
 * caller is not one (Studio > Modules de la plateforme). Evaluated on every
 * request, after the `api` group applied the stored settings: no restart.
 * A brick that is an admin screen by nature (`admin_only`) keeps the refusal of
 * its own role middleware (403) for non-administrators while `admins`.
 * Second parameter `machine` (`feature:metrics,machine`): a token-protected
 * machine endpoint (Prometheus scrape) that has no user, kept for `admins`.
 */
class EnsureFeatureEnabled
{
    public function __construct(private readonly PlatformFeatures $features) {}

    public function handle(Request $request, Closure $next, string $feature, string ...$options): Response
    {
        // An admin screen by nature keeps its own role/permission refusal (403) for
        // the others while it is `admins`; only `off` makes it vanish for everybody.
        $lenient = in_array('machine', $options, true) || PlatformFeatures::isAdminOnly($feature);

        if (! $this->features->availableTo($feature, $lenient || PlatformFeatures::isAdministrator($request))) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
