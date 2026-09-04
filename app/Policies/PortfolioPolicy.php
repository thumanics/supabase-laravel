<?php

namespace App\Policies;

use App\Models\Portfolio;
use App\Models\User;
use App\Services\OrionPolicyService;

/**
 * The asset registry is read by every authenticated account (the fund's teams
 * all consult it) and written by administrators only.
 */
class PortfolioPolicy
{
    public function viewAny(?User $user): bool
    {
        return OrionPolicyService::viewAny($user);
    }

    public function view(?User $user, Portfolio $portfolio): bool
    {
        return OrionPolicyService::view($user, $portfolio);
    }

    public function create(?User $user): bool
    {
        return OrionPolicyService::create($user);
    }

    public function update(?User $user, Portfolio $portfolio): bool
    {
        return OrionPolicyService::update($user, $portfolio);
    }

    public function delete(?User $user, Portfolio $portfolio): bool
    {
        return OrionPolicyService::delete($user, $portfolio);
    }

    public function restore(?User $user, Portfolio $portfolio): bool
    {
        return OrionPolicyService::restore($user, $portfolio);
    }

    public function forceDelete(?User $user, Portfolio $portfolio): bool
    {
        return OrionPolicyService::forceDelete($user, $portfolio);
    }

    public function search(?User $user): bool
    {
        return OrionPolicyService::search($user);
    }

    public function batch(?User $user): bool
    {
        return OrionPolicyService::batch($user);
    }
}
