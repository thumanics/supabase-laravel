<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;

/**
 * Who may administer the publications from the Studio: a user holding one
 * of `realtime.admin_roles` (spatie/laravel-permission `hasAnyRole`) whose
 * account is active (verified, not blocked: AccountState). No role
 * configured, or a user model without roles: nobody.
 */
class AdminGate
{
    public function __construct(private readonly Repository $config) {}

    public function allows(?Authenticatable $user): bool
    {
        if ($user === null || ! method_exists($user, 'hasAnyRole') || ! AccountState::isActive($user)) {
            return false;
        }

        $roles = array_values(array_filter((array) $this->config->get('realtime.admin_roles', ['admin']), 'is_string'));

        return $roles !== [] && (bool) $user->hasAnyRole($roles);
    }
}
