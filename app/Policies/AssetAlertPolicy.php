<?php

namespace App\Policies;

use App\Models\AssetAlert;
use App\Models\User;
use App\Services\OrionPolicyService;

/**
 * An alert is a finding, not a resource one composes.
 *
 * Reads are open to any authenticated account, like the rest of the domain:
 * everybody who can see an asset can see what is wrong with it. Every write
 * door through Orion is CLOSED — `create`, `update`, `delete`, `restore` and
 * `batch` all return false — because the single writer of the table is
 * AssetAlertEvaluator. Leaving `create` open to administrators would let a
 * hand-made row bypass the "one live alert per (asset, type, metric)"
 * invariant the evaluator upholds, and an alert stream nobody trusts is worse
 * than no alerts at all.
 *
 * The only mutations a human performs are the two lifecycle acts below, and
 * both are administration.
 */
class AssetAlertPolicy
{
    /**
     * "I have seen it and I am dealing with it."
     */
    public function acknowledge(?User $user, AssetAlert $assetAlert): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    /**
     * "It is fixed." Closing an alert by hand is an administration act: the
     * evaluator closes the others on its own when the figures recover.
     */
    public function resolve(?User $user, AssetAlert $assetAlert): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    public function viewAny(?User $user): bool
    {
        return OrionPolicyService::viewAny($user);
    }

    public function view(?User $user, AssetAlert $assetAlert): bool
    {
        return OrionPolicyService::view($user, $assetAlert);
    }

    public function create(?User $user): bool
    {
        return false;
    }

    public function update(?User $user, AssetAlert $assetAlert): bool
    {
        return false;
    }

    public function delete(?User $user, AssetAlert $assetAlert): bool
    {
        return false;
    }

    public function restore(?User $user, AssetAlert $assetAlert): bool
    {
        return false;
    }

    public function forceDelete(?User $user, AssetAlert $assetAlert): bool
    {
        return false;
    }

    public function search(?User $user): bool
    {
        return OrionPolicyService::search($user);
    }

    public function batch(?User $user): bool
    {
        return false;
    }
}
