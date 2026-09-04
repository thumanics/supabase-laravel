<?php

namespace App\Policies;

use App\Models\MetricImport;
use App\Models\User;
use App\Services\OrionPolicyService;

/**
 * An import row is an audit record, not a resource one composes.
 *
 * Reads are open to any authenticated account so the UI can poll an upload it
 * started; `create`, `update` and `restore` are refused outright — the only way
 * a row appears is POST /api/assets/{asset}/metrics/import, which is gated by
 * the `import` ability below. Leaving `create` open here would give Orion a
 * second, unvalidated door into the audit trail.
 */
class MetricImportPolicy
{
    /**
     * Uploading a measurement file is an administration act.
     */
    public function import(?User $user): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    public function viewAny(?User $user): bool
    {
        return OrionPolicyService::viewAny($user);
    }

    public function view(?User $user, MetricImport $metricImport): bool
    {
        return OrionPolicyService::view($user, $metricImport);
    }

    public function create(?User $user): bool
    {
        return false;
    }

    public function update(?User $user, MetricImport $metricImport): bool
    {
        return false;
    }

    public function delete(?User $user, MetricImport $metricImport): bool
    {
        return OrionPolicyService::delete($user, $metricImport);
    }

    public function restore(?User $user, MetricImport $metricImport): bool
    {
        return false;
    }

    public function forceDelete(?User $user, MetricImport $metricImport): bool
    {
        return OrionPolicyService::forceDelete($user, $metricImport);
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
