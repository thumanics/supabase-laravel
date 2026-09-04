<?php

namespace App\Policies;

use App\Models\User;
use App\Services\OrionPolicyService;

/**
 * Accounts are administrator-managed. A user may read and update their own
 * record only; listing, creating, deleting and batch operations require the
 * admin role. Sensitive columns (roles, permissions, is_blocked, ...) are
 * additionally guarded in UsersController and by User::$fillable.
 */
class UserPolicy
{
    public function viewAny(?User $user): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    public function view(?User $user, User $model): bool
    {
        return $this->isSelfOrAdmin($user, $model);
    }

    public function create(?User $user): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    public function update(?User $user, User $model): bool
    {
        return $this->isSelfOrAdmin($user, $model);
    }

    public function delete(?User $user, User $model): bool
    {
        return OrionPolicyService::isAdmin($user) && $user->id !== $model->id;
    }

    public function restore(?User $user, User $model): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    public function forceDelete(?User $user, User $model): bool
    {
        return OrionPolicyService::isAdmin($user) && $user->id !== $model->id;
    }

    public function search(?User $user): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    public function batch(?User $user): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    private function isSelfOrAdmin(?User $user, User $model): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->id === $model->id || OrionPolicyService::isAdmin($user);
    }
}
