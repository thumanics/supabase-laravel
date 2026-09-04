<?php

namespace App\Services;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Shared authorization rules for the Orion-managed reference resources
 * (roles, permissions, menus, categories, countries, languages).
 *
 * Reads are open to any authenticated account; every mutation is reserved to
 * administrators. Before 2026-09-04 every method returned `$user !== null`,
 * which let any logged-in account create roles, delete menus or rewrite
 * permissions (see the security audit, VULN-001).
 */
class OrionPolicyService
{
    public const ADMIN_ROLE = 'admin';

    public static function isAdmin(?Authenticatable $user): bool
    {
        return $user !== null
            && method_exists($user, 'hasRole')
            && $user->hasRole(self::ADMIN_ROLE);
    }

    public static function viewAny(?Authenticatable $user): bool
    {
        return $user !== null;
    }

    public static function view(?Authenticatable $user, $resource): bool
    {
        return $user !== null;
    }

    public static function create(?Authenticatable $user): bool
    {
        return self::isAdmin($user);
    }

    public static function update(?Authenticatable $user, $resource): bool
    {
        return self::isAdmin($user);
    }

    public static function delete(?Authenticatable $user, $resource): bool
    {
        return self::isAdmin($user);
    }

    public static function restore(?Authenticatable $user, $resource): bool
    {
        return self::isAdmin($user);
    }

    public static function forceDelete(?Authenticatable $user, $resource): bool
    {
        return self::isAdmin($user);
    }

    public static function search(?Authenticatable $user): bool
    {
        return $user !== null;
    }

    public static function batch(?Authenticatable $user): bool
    {
        return self::isAdmin($user);
    }
}
