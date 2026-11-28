<?php

declare(strict_types=1);

namespace Tests\Feature\Projects\Support;

use App\Models\Country;
use App\Models\User;

/**
 * Test policy of the private `vault` table: nobody, not even a user, lists
 * or writes it. Only the service (a project's secret key) gets through.
 */
class RefusingCountryPolicy
{
    public function viewAny(?User $user): bool
    {
        return false;
    }

    public function view(?User $user, Country $country): bool
    {
        return false;
    }

    public function create(?User $user): bool
    {
        return false;
    }

    public function update(?User $user, Country $country): bool
    {
        return false;
    }

    public function delete(?User $user, Country $country): bool
    {
        return false;
    }
}
