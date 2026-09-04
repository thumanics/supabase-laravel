<?php

namespace App\Policies;

use App\Models\AssetMetric;
use App\Models\User;
use App\Services\OrionPolicyService;

/**
 * Measurements are readable by any authenticated account (dashboards need
 * them); creating or correcting one by hand is an administration act and is
 * reserved to administrators, exactly like the CSV upload.
 */
class AssetMetricPolicy
{
    public function viewAny(?User $user): bool
    {
        return OrionPolicyService::viewAny($user);
    }

    public function view(?User $user, AssetMetric $assetMetric): bool
    {
        return OrionPolicyService::view($user, $assetMetric);
    }

    public function create(?User $user): bool
    {
        return OrionPolicyService::create($user);
    }

    public function update(?User $user, AssetMetric $assetMetric): bool
    {
        return OrionPolicyService::update($user, $assetMetric);
    }

    public function delete(?User $user, AssetMetric $assetMetric): bool
    {
        return OrionPolicyService::delete($user, $assetMetric);
    }

    public function restore(?User $user, AssetMetric $assetMetric): bool
    {
        return OrionPolicyService::restore($user, $assetMetric);
    }

    public function forceDelete(?User $user, AssetMetric $assetMetric): bool
    {
        return OrionPolicyService::forceDelete($user, $assetMetric);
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
