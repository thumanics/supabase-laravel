<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use SupabaseLaravel\Cron\Contracts\AdminResolver;

/**
 * Admin = user holding one of `cron.admin_roles` (spatie/laravel-permission
 * `hasAnyRole`, when the user model has it) whose account is not blocked.
 *
 * The blocked check is defence in depth: the routes already carry the
 * application's account gates (`cron.routes.auth_middleware`), but a
 * resolver reached another way (a console command, a custom route) must
 * never let a blocked administrator schedule commands.
 */
final class RoleAdminResolver implements AdminResolver
{
    public function __construct(private readonly Repository $config) {}

    public function isAdmin(?Authenticatable $user): bool
    {
        if ($user === null || ! method_exists($user, 'hasAnyRole') || $this->isBlocked($user)) {
            return false;
        }

        $roles = array_values(array_filter((array) $this->config->get('cron.admin_roles', ['admin']), 'is_string'));

        return $roles !== [] && (bool) $user->hasAnyRole($roles);
    }

    /**
     * `isBlocked()` when the user model exposes it (App\Models\User),
     * otherwise an `is_blocked` attribute; a model with neither is not blocked.
     */
    private function isBlocked(Authenticatable $user): bool
    {
        if (method_exists($user, 'isBlocked')) {
            return (bool) $user->isBlocked();
        }

        if (method_exists($user, 'getAttribute')) {
            return (bool) $user->getAttribute('is_blocked');
        }

        return false;
    }
}
