<?php

namespace App\Policies;

use App\Models\Module;
use App\Models\User;
use App\Services\OrionPolicyService;

/**
 * Module definitions are readable by any authenticated account (the Angular
 * runtime needs the manifest to render its menu) and writable by administrators
 * only.
 */
class ModulePolicy
{
    public function viewAny(?User $user): bool
    {
        return OrionPolicyService::viewAny($user);
    }

    public function view(?User $user, Module $module): bool
    {
        return OrionPolicyService::view($user, $module);
    }

    public function create(?User $user): bool
    {
        return OrionPolicyService::create($user);
    }

    public function update(?User $user, Module $module): bool
    {
        return OrionPolicyService::update($user, $module);
    }

    public function delete(?User $user, Module $module): bool
    {
        return OrionPolicyService::delete($user, $module);
    }

    public function restore(?User $user, Module $module): bool
    {
        return OrionPolicyService::restore($user, $module);
    }

    public function forceDelete(?User $user, Module $module): bool
    {
        return OrionPolicyService::forceDelete($user, $module);
    }

    /**
     * Searching definitions is an administration screen, not a runtime need:
     * the front reads /api/modules-manifest instead.
     */
    public function search(?User $user): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    public function batch(?User $user): bool
    {
        return OrionPolicyService::batch($user);
    }
}
