<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\User;

/**
 * Orion lets everybody through, except for deleting an item named "frozen":
 * Row Level Security decides which items a caller sees and writes.
 */
class ItemPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, Item $model): bool
    {
        return true;
    }

    public function create(?User $user): bool
    {
        return true;
    }

    public function update(?User $user, Item $model): bool
    {
        return true;
    }

    public function delete(?User $user, Item $model): bool
    {
        return $model->name !== 'frozen';
    }
}
