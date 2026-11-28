<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Contracts;

use Illuminate\Http\Request;

/**
 * Supabase's `service_role` credential on /auth/v1/admin/*: the application
 * tells whether a request without a user comes from its trusted server (a
 * verified secret key, for instance). Unbound: never, every administration
 * request needs an administrator.
 *
 * Only asked when no user was resolved: a user always wins.
 */
interface ServiceCaller
{
    /**
     * Whether the request, which carries no user, runs as the service.
     */
    public function actsAsService(Request $request): bool;
}
