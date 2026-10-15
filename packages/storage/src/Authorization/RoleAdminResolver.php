<?php

namespace SupabaseLaravel\Storage\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Storage\Contracts\AdminResolver;

/**
 * Admin = user holding one of `supabase-storage.admin_roles`
 * (spatie/laravel-permission `hasAnyRole`, when the user model has it).
 */
class RoleAdminResolver implements AdminResolver
{
    public function isAdmin(?Authenticatable $user): bool
    {
        if ($user === null || ! method_exists($user, 'hasAnyRole')) {
            return false;
        }

        $roles = (array) config('supabase-storage.admin_roles', ['admin']);

        return $roles !== [] && (bool) $user->hasAnyRole($roles);
    }
}
