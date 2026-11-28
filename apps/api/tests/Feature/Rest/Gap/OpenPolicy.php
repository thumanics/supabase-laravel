<?php

declare(strict_types=1);

namespace Tests\Feature\Rest\Gap;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Orion policy of the fixture tables: everything is allowed, so the
 * PostgreSQL policies alone decide what a caller reads and writes.
 */
class OpenPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, Model $row): bool
    {
        return true;
    }

    public function create(?User $user): bool
    {
        return true;
    }

    public function update(?User $user, Model $row): bool
    {
        return true;
    }

    public function delete(?User $user, Model $row): bool
    {
        return true;
    }
}
