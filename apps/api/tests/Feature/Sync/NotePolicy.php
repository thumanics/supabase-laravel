<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\User;

/**
 * Orion lets everybody through: only Row Level Security decides which notes
 * a caller reads.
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
}
