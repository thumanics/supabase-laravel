<?php

namespace App\Policies;

use App\Models\Asset;
use App\Models\User;
use App\Services\OrionPolicyService;

/**
 * Same rule as PortfolioPolicy: the registry is readable by any authenticated
 * account, and only administrators may change what the fund owns.
 */
class AssetPolicy
{
    public function viewAny(?User $user): bool
    {
        return OrionPolicyService::viewAny($user);
    }

    public function view(?User $user, Asset $asset): bool
    {
        return OrionPolicyService::view($user, $asset);
    }

    public function create(?User $user): bool
    {
        return OrionPolicyService::create($user);
    }

    public function update(?User $user, Asset $asset): bool
    {
        return OrionPolicyService::update($user, $asset);
    }

    public function delete(?User $user, Asset $asset): bool
    {
        return OrionPolicyService::delete($user, $asset);
    }

    public function restore(?User $user, Asset $asset): bool
    {
        return OrionPolicyService::restore($user, $asset);
    }

    public function forceDelete(?User $user, Asset $asset): bool
    {
        return OrionPolicyService::forceDelete($user, $asset);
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
