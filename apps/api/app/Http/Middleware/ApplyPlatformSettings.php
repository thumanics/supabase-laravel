<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Studio\PlatformSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * First middleware of the `api` group (with ApplyAuthSettings): copies the
 * platform settings stored by an administrator into the config of this request.
 */
class ApplyPlatformSettings
{
    public function __construct(private readonly PlatformSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->settings->apply();

        return $next($request);
    }
}
