<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\User;

/**
 * Orion lets everybody through: only Row Level Security decides which notes
 * a caller reads and changes.
 */
class NotePolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, Note $model): bool
    {
        return true;
    }

    public function create(?User $user): bool
    {
        return true;
    }

    public function delete(?User $user, Note $model): bool
    {
        return true;
    }

    /** A note titled "frozen" can be seen but not changed. */
    public function update(?User $user, Note $model): bool
    {
        return $model->title !== 'frozen';
    }
}
