<?php

declare(strict_types=1);

namespace App\Platform;

use Illuminate\Http\Request;

/**
 * The scope a platform API key needs for each route of /platform/v1. A route
 * that is not listed here is refused to every key (deny by default); the
 * console session of an administrator is not concerned.
 */
final class PlatformKeyScopes
{
    /**
     * `METHOD uri` (without the `platform/v1/` prefix) to scope.
     *
     * @var array<string, string>
     */
    private const MAP = [
        'GET projects' => 'projects:read',
        'POST projects' => 'projects:write',
        'GET projects/{ref}' => 'projects:read',
        'DELETE projects/{ref}' => 'projects:write',
        'POST projects/{ref}/migrate' => 'projects:write',
        'POST projects/{ref}/suspend' => 'projects:write',
        'POST projects/{ref}/resume' => 'projects:write',
        'GET operations/{id}' => 'projects:read',
        'GET projects/{ref}/operations' => 'projects:read',
        'GET projects/{ref}/limits' => 'projects:read',
        'PUT projects/{ref}/limits' => 'projects:write',
        'POST projects/{ref}/admins' => 'projects:write',
        'GET projects/{ref}/domains' => 'projects:read',
        'POST projects/{ref}/domains' => 'projects:write',
        'DELETE projects/{ref}/domains/{id}' => 'projects:write',
        'GET projects/{ref}/origins' => 'projects:read',
        'POST projects/{ref}/origins' => 'projects:write',
        'DELETE projects/{ref}/origins/{id}' => 'projects:write',
        'GET projects/{ref}/keys' => 'keys:manage',
        'POST projects/{ref}/keys' => 'keys:manage',
        'DELETE projects/{ref}/keys/{id}' => 'keys:manage',
        'GET projects/{ref}/usage' => 'usage:read',
        'GET projects/{ref}/backups' => 'backups:read',
        'POST projects/{ref}/backups' => 'backups:write',
        'GET settings' => 'projects:read',
        'PUT settings' => 'settings:write',
    ];

    /** The scope a request needs, or null when no key may reach the route. */
    public static function required(Request $request): ?string
    {
        $route = $request->route();

        if ($route === null) {
            return null;
        }

        $method = $request->isMethod('HEAD') ? 'GET' : $request->getMethod();
        $uri = preg_replace('#^platform/v1/#', '', $route->uri());

        return self::MAP[$method.' '.$uri] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public static function map(): array
    {
        return self::MAP;
    }
}
