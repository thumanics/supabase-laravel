<?php

declare(strict_types=1);

namespace Tests\Feature\Auth\Support;

use App\Models\User;

/**
 * Orion allows everything: only the row policies of PostgreSQL decide.
 */
class ThirdPartyNotePolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, ThirdPartyNote $note): bool
    {
        return true;
    }

    public function create(?User $user): bool
    {
        return true;
    }

    public function update(?User $user, ThirdPartyNote $note): bool
    {
        return true;
    }

    public function delete(?User $user, ThirdPartyNote $note): bool
    {
        return true;
    }
}
