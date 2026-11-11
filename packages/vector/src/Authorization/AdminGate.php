<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;

/**
 * Who may read the state of the package and queue a re-indexing: a user
 * holding one of `vector.admin_roles` (spatie/laravel-permission
 * `hasAnyRole`) whose account is not blocked. No role configured, or a
 * user model without roles: nobody.
 */
class AdminGate
{
    public function __construct(private readonly Repository $config) {}

    public function allows(?Authenticatable $user): bool
    {
        if ($user === null || ! method_exists($user, 'hasAnyRole') || $this->isBlocked($user)) {
            return false;
        }

        $roles = array_values(array_filter((array) $this->config->get('vector.admin_roles', ['admin']), 'is_string'));

        return $roles !== [] && (bool) $user->hasAnyRole($roles);
    }

    private function isBlocked(Authenticatable $user): bool
    {
        if (method_exists($user, 'isBlocked')) {
            return (bool) $user->isBlocked();
        }

        return method_exists($user, 'getAttribute') && (bool) $user->getAttribute('is_blocked');
    }
}
