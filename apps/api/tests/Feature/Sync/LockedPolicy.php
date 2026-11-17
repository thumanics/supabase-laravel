<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\User;

class LockedPolicy
{
    public function viewAny(?User $user): bool
    {
        return false;
    }

    public function view(?User $user, Locked $model): bool
    {
        return false;
    }
}
