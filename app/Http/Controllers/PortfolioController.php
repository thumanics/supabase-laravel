<?php

namespace App\Http\Controllers;

use App\Http\Requests\PortfolioRequest;
use App\Http\Resources\Collections\PortfolioCollection;
use App\Http\Resources\PortfolioResource;
use App\Models\Asset;
use App\Models\Portfolio;
use App\Policies\PortfolioPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Gate;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;

/**
 * CRUD over the portfolios of the fund.
 *
 * Reads are open to any authenticated account (PortfolioPolicy), writes are
 * reserved to administrators — which is why the resource is registered in the
 * authenticated group rather than inside the `role:admin` sub-group.
 */
class PortfolioController extends Controller
{
    protected $model = Portfolio::class;

    protected $policy = PortfolioPolicy::class;

    protected $resource = PortfolioResource::class;

    protected $collectionResource = PortfolioCollection::class;

    protected $request = PortfolioRequest::class;

    public function limit(): int
    {
        return config('app.limit_pagination');
    }

    public function maxLimit(): int
    {
        return config('app.max_pagination');
    }

    /**
     * @return array<int, string>
     */
    public function searchableBy(): array
    {
        return ['name', 'slug', 'manager', 'description'];
    }

    /**
     * @return array<int, string>
     */
    public function sortableBy(): array
    {
        return ['name', 'slug', 'currency', 'is_active', 'created_at', 'updated_at'];
    }

    /**
     * @return array<int, string>
     */
    public function filterableBy(): array
    {
        return ['id', 'name', 'slug', 'manager', 'currency', 'is_active', 'created_at'];
    }

    /**
     * @return array<int, string>
     */
    public function includes(): array
    {
        return ['assets', 'creator'];
    }

    /**
     * Every fetch carries the number of assets, so no caller ever has to load
     * the collection just to count it.
     *
     * @param  array<int, string>  $requestedRelations
     */
    protected function buildFetchQuery(Request $request, array $requestedRelations): Builder
    {
        return parent::buildFetchQuery($request, $requestedRelations)->withCount('assets');
    }

    /**
     * `created_by` is not fillable: it is stamped here from the authenticated
     * user, never taken from the payload.
     */
    protected function beforeStore(Request $request, Model $entity)
    {
        $entity->created_by = $request->user()?->id;

        return null;
    }

    /**
     * Aggregated view of a portfolio: how many assets it holds, how they split
     * by status and by type, the installed capacity per unit and the expected
     * annual figures.
     *
     * Everything is computed with grouped aggregates in SQL. No user input ever
     * reaches a raw expression: the only variable is the portfolio key, and it
     * is bound by the where clause.
     */
    public function overview(HttpRequest $request, Portfolio $portfolio): JsonResponse
    {
        Gate::authorize('view', $portfolio);

        $totals = Asset::query()
            ->where('portfolio_id', $portfolio->id)
            ->selectRaw('COUNT(*) as assets_total')
            ->selectRaw('SUM(expected_annual_production) as expected_annual_production')
            ->selectRaw('SUM(expected_annual_revenue) as expected_annual_revenue')
            ->first();

        $byStatus = Asset::query()
            ->where('portfolio_id', $portfolio->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total)
            ->all();

        $byType = Asset::query()
            ->where('portfolio_id', $portfolio->id)
            ->selectRaw('type, COUNT(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type')
            ->map(fn ($total): int => (int) $total)
            ->all();

        $assetsTotal = (int) ($totals->assets_total ?? 0);
        $portfolio->assets_count = $assetsTotal;

        return response()->json([
            'data' => [
                'portfolio' => PortfolioResource::payload($portfolio),
                'assets_total' => $assetsTotal,
                'assets_by_status' => (object) $byStatus,
                'assets_by_type' => (object) $byType,
                'capacity_by_unit' => (object) $this->capacityByUnit($portfolio),
                'expected_annual_production' => round((float) ($totals->expected_annual_production ?? 0), 3),
                'expected_annual_revenue' => round((float) ($totals->expected_annual_revenue ?? 0), 2),
                'currency' => $portfolio->currency,
            ],
        ]);
    }

    /**
     * Installed capacity per unit. Grouping happens in SQL on (type,
     * capacity_unit); the null units are only then resolved in PHP against the
     * default unit of their type, because that default lives in config and not
     * in the database.
     *
     * @return array<string, float>
     */
    private function capacityByUnit(Portfolio $portfolio): array
    {
        $types = (array) config('assets.types', []);
        $capacityByUnit = [];

        $rows = Asset::query()
            ->where('portfolio_id', $portfolio->id)
            ->whereNotNull('capacity_value')
            ->selectRaw('type, capacity_unit, SUM(capacity_value) as total')
            ->groupBy('type', 'capacity_unit')
            ->get();

        foreach ($rows as $row) {
            $unit = filled($row->capacity_unit)
                ? $row->capacity_unit
                : ($types[$row->type]['capacity_unit'] ?? 'unit');

            $capacityByUnit[$unit] = round(($capacityByUnit[$unit] ?? 0.0) + (float) $row->total, 3);
        }

        return $capacityByUnit;
    }
}
