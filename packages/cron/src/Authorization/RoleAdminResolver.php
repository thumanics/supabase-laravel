<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use SupabaseLaravel\Cron\Contracts\AdminResolver;

/**
 * Admin = user holding one of `cron.admin_roles` (spatie/laravel-permission
 * `hasAnyRole`, when the user model has it).
 */
final class RoleAdminResolver implements AdminResolver
{
    public function __construct(private readonly Repository $config) {}

    public function isAdmin(?Authenticatable $user): bool
    {
        if ($user === null || ! method_exists($user, 'hasAnyRole')) {
            return false;
        }

        $roles = array_values(array_filter((array) $this->config->get('cron.admin_roles', ['admin']), 'is_string'));

        return $roles !== [] && (bool) $user->hasAnyRole($roles);
    }
}
