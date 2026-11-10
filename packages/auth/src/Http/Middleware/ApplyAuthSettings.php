<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use Symfony\Component\HttpFoundation\Response;

/**
 * First middleware of the `api` group: copies the auth settings stored by
 * an administrator (auth_settings, cached) into the config of this request,
 * so that the session lifetimes, the token TTLs, the enabled providers, the
 * sign-up switch and the password length it reads are the current ones.
 */
class ApplyAuthSettings
{
    public function __construct(private readonly AuthSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->settings->apply();

        return $next($request);
    }
}
