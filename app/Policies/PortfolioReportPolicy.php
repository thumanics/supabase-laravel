<?php

namespace App\Policies;

use App\Models\PortfolioReport;
use App\Models\User;
use App\Services\OrionPolicyService;

/**
 * A report is an archived deliverable, not a resource one composes.
 *
 * Reads are open to any authenticated account — the whole point is that the
 * fund's people can pull last quarter's PDF back out — while `create`,
 * `update`, `restore` and `batch` are refused outright: the single way a row
 * appears is POST /api/portfolios/{portfolio:slug}/reports, gated by the
 * `generate` ability below. Leaving `create` open would give Orion a second,
 * unvalidated door that skips the period derivation entirely.
 */
class PortfolioReportPolicy
{
    /**
     * Generating an investor report is an administration act.
     */
    public function generate(?User $user): bool
    {
        return OrionPolicyService::isAdmin($user);
    }

    public function viewAny(?User $user): bool
    {
        return OrionPolicyService::viewAny($user);
    }

    public function view(?User $user, PortfolioReport $portfolioReport): bool
    {
        return OrionPolicyService::view($user, $portfolioReport);
    }

    public function create(?User $user): bool
    {
        return false;
    }

    public function update(?User $user, PortfolioReport $portfolioReport): bool
    {
        return false;
    }

    public function delete(?User $user, PortfolioReport $portfolioReport): bool
    {
        return OrionPolicyService::delete($user, $portfolioReport);
    }

    public function restore(?User $user, PortfolioReport $portfolioReport): bool
    {
        return false;
    }

    public function forceDelete(?User $user, PortfolioReport $portfolioReport): bool
    {
        return OrionPolicyService::forceDelete($user, $portfolioReport);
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
