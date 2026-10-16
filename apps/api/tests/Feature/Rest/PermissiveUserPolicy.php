<?php

declare(strict_types=1);

namespace Tests\Feature\Rest;

use App\Models\User;

/**
 * Test policy of the `directory` table (users): Orion allows everything, so
 * the only thing standing between a member and another account's row is
 * Row Level Security.
 */
class PermissiveUserPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, User $model): bool
    {
        return true;
    }

    public function create(?User $user): bool
    {
        return true;
    }

    public function update(?User $user, User $model): bool
    {
        return true;
    }

    public function delete(?User $user, User $model): bool
    {
        return true;
    }
}
