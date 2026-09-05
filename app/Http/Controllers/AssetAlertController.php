<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssetAlertRequest;
use App\Http\Resources\AssetAlertResource;
use App\Http\Resources\Collections\AssetAlertCollection;
use App\Models\Asset;
use App\Models\AssetAlert;
use App\Models\Portfolio;
use App\Policies\AssetAlertPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;

/**
 * The alerts raised against the assets of the fund.
 *
 * READ-ONLY through Orion. `create`, `update`, `delete` and `batch` are refused
 * by AssetAlertPolicy: the only writer of this table is AssetAlertEvaluator,
 * which is what upholds the "one live alert per (asset, type, metric)"
 * invariant. A hand-made row would slip straight past it.
 *
 * The two lifecycle acts a human performs — acknowledging and resolving — live
 * here as explicit admin-only actions and are declared BEFORE the Orion
 * resource in routes/api.php, otherwise Orion's `{asset_alert}` routes swallow
 * the trailing segment.
 */
class AssetAlertController extends Controller
{
    protected $model = AssetAlert::class;

    protected $policy = AssetAlertPolicy::class;

    protected $resource = AssetAlertResource::class;

    protected $collectionResource = AssetAlertCollection::class;

    protected $request = AssetAlertRequest::class;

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
        return ['type', 'metric', 'severity', 'status'];
    }

    /**
     * `severity` sorts alphabetically, which puts `critical` before `warning`
     * ascending — the useful order. A caller that wants the worst first should
     * therefore ask for `severity` ascending, not descending.
     *
     * @return array<int, string>
     */
    public function sortableBy(): array
    {
        return ['raised_at', 'severity', 'achievement_rate'];
    }

    /**
     * @return array<int, string>
     */
    public function filterableBy(): array
    {
        return ['asset_id', 'portfolio_id', 'type', 'severity', 'status', 'metric'];
    }

    /**
     * @return array<int, string>
     */
    public function includes(): array
    {
        return ['asset', 'portfolio', 'acknowledger'];
    }

    /**
     * @param  array<int, string>  $requestedRelations
     */
    protected function buildFetchQuery(Request $request, array $requestedRelations): Builder
    {
        return $this->prepare(parent::buildFetchQuery($request, $requestedRelations), $request);
    }

    /**
     * Orion routes the listing through `buildIndexFetchQuery`; the preparation
     * is repeated here for the same reason AssetController repeats its own —
     * relying on the delegation alone left the listing without the flat parent
     * identity and without the default order.
     *
     * @param  array<int, string>  $requestedRelations
     */
    protected function buildIndexFetchQuery(Request $request, array $requestedRelations): Builder
    {
        return $this->prepare(parent::buildIndexFetchQuery($request, $requestedRelations), $request);
    }

    /**
     * Carries the asset's and the portfolio's identity as scalar columns, and
     * pins the default order.
     *
     * Sub-selects rather than an eager load: Orion's RelationsResolver strips
     * every relation the caller did not explicitly include, right before
     * serialisation, so an eager load would leave the resource lazy-loading one
     * asset per row (see the same note on AssetController).
     *
     * An alert list with no order is unreadable, so the newest finding wins by
     * default. An explicit `sort` descriptor still overrides it: Orion applies
     * it after this.
     */
    private function prepare(Builder $query, Request $request): Builder
    {
        $asset = fn (string $column) => Asset::query()
            ->select($column)
            ->whereColumn('assets.id', 'asset_alerts.asset_id')
            ->limit(1);

        $portfolio = fn (string $column) => Portfolio::query()
            ->select($column)
            ->whereColumn('portfolios.id', 'asset_alerts.portfolio_id')
            ->limit(1);

        $query->addSelect([
            'asset_alerts.*',
            'asset_name' => $asset('name'),
            'asset_slug' => $asset('slug'),
            'portfolio_name' => $portfolio('name'),
            'portfolio_slug' => $portfolio('slug'),
        ]);

        if ($request->get('sort', []) === []) {
            $query->orderByDesc('raised_at')->orderByDesc('id');
        }

        return $query;
    }

    /**
     * POST /api/asset-alerts/{alert}/acknowledge
     *
     * "I have seen it and I am dealing with it." The alert stays LIVE — it is
     * not a way to make a problem disappear — but the evaluator stops
     * re-announcing it, unless the severity escalates, which reopens it.
     */
    public function acknowledge(HttpRequest $request, string $alert): JsonResponse
    {
        $model = $this->locate($alert);

        if ($model === null) {
            return response()->json(['message' => 'Unknown alert.'], 404);
        }

        Gate::authorize('acknowledge', $model);

        if ($model->isResolved()) {
            throw ValidationException::withMessages([
                'status' => 'This alert is already resolved and can no longer be acknowledged.',
            ]);
        }

        $model->status = AssetAlert::STATUS_ACKNOWLEDGED;
        $model->acknowledged_at = now();
        $model->acknowledged_by = $request->user()?->id;
        $model->save();

        return response()->json([
            'message' => __('asset_alerts.acknowledged'),
            'data' => AssetAlertResource::payload($model),
        ]);
    }

    /**
     * POST /api/asset-alerts/{alert}/resolve
     *
     * Closing an alert by hand, for the cases the figures will never close on
     * their own (an operator's meter was wrong, an asset went to maintenance).
     * Re-resolving an already closed alert is refused rather than silently
     * re-stamping `resolved_at`, which would rewrite the audit trail.
     */
    public function resolve(HttpRequest $request, string $alert): JsonResponse
    {
        $model = $this->locate($alert);

        if ($model === null) {
            return response()->json(['message' => 'Unknown alert.'], 404);
        }

        Gate::authorize('resolve', $model);

        if ($model->isResolved()) {
            throw ValidationException::withMessages([
                'status' => 'This alert is already resolved.',
            ]);
        }

        $model->status = AssetAlert::STATUS_RESOLVED;
        $model->resolved_at = now();
        $model->save();

        return response()->json([
            'message' => __('asset_alerts.resolved'),
            'data' => AssetAlertResource::payload($model),
        ]);
    }

    /**
     * Alerts are addressed by id only: they carry no slug and no business
     * reference, and the route already constrains the segment to digits.
     */
    private function locate(string $key): ?AssetAlert
    {
        return ctype_digit($key) ? AssetAlert::find((int) $key) : null;
    }
}
