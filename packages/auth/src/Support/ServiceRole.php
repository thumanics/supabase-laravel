<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Contracts\ServiceCaller;

/**
 * The service as the caller of the administration (GoTrue: a JWT of role
 * `service_role`). AuthorizeAdministration marks the request once the
 * application (ServiceCaller) admitted it; the Form Requests and the
 * services read that mark, never a missing user: a null actor elsewhere
 * means the person themself or the system.
 */
final class ServiceRole
{
    /** The `by` written in auth_audit_log for an action of the service. */
    public const ACTOR = 'service_role';

    /** Request attribute set by AuthorizeAdministration for a service caller. */
    public const ATTRIBUTE = 'supabase-auth.service_role';

    /**
     * Whether the request runs as the service: no user, and the application
     * says so.
     */
    public static function admits(Request $request): bool
    {
        return $request->user() === null
            && app()->bound(ServiceCaller::class)
            && app(ServiceCaller::class)->actsAsService($request);
    }

    /**
     * Whether the request was admitted as the service by AuthorizeAdministration.
     */
    public static function marked(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) === true && $request->user() === null;
    }

    /**
     * Whether the current request is an administration request of the service.
     */
    public static function current(): bool
    {
        return app()->bound('request') && self::marked(app('request'));
    }

    /**
     * Who acted, for auth_audit_log: the account, `service_role`, or nobody.
     */
    public static function actor(?Authenticatable $by): int|string|null
    {
        if ($by !== null) {
            $id = $by->getAuthIdentifier();

            return is_int($id) || is_string($id) ? $id : null;
        }

        return self::current() ? self::ACTOR : null;
    }
}
