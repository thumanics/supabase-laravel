<?php

namespace Tests\Feature\Rest;

use App\Models\Country;
use App\Models\User;
use App\Services\OrionPolicyService;

/**
 * Test policy of the public `atlas` table: anyone reads, admins write.
 */
class GuestReadablePolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, Country $country): bool
    {
        return true;
    }

    public function create(?User $user): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    public function update(?User $user, Country $country): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    public function delete(?User $user, Country $country): bool
    {
        return OrionPolicyService::isAdmin($user);
    }
}
