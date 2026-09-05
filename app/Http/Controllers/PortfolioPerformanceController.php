<?php

namespace App\Http\Controllers;

use App\Models\AssetMetric;
use App\Models\Portfolio;
use App\Services\Alerts\PortfolioPerformanceBuilder;
use App\Services\Metrics\MetricSeriesBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The consolidated performance of a portfolio: what the dashboard draws.
 *
 * Reads are open to any authenticated account, like the rest of the domain —
 * `Gate::authorize('view', $portfolio)` and no more. Admin-only would make the
 * headline number of the application invisible to the people it is for.
 *
 * A separate controller rather than a method on PortfolioController: this one
 * is a plain Laravel controller, while PortfolioController is an Orion resource
 * whose base class carries a whole CRUD machinery this endpoint has no use for.
 */
class PortfolioPerformanceController extends Controller
{
    /**
     * GET /api/portfolios/{portfolio:slug}/performance
     *
     * `metric` and `granularity` are checked against allow-lists built from
     * config/assets.php BEFORE a query is touched; neither is ever interpolated
     * into SQL. The range is then bounded by the same MAX_POINTS guard the
     * per-asset series endpoint uses, so a day-granularity request over a
     * decade is refused with a 422 instead of being built.
     */
    public function __invoke(
        Request $request,
        PortfolioPerformanceBuilder $builder,
        MetricSeriesBuilder $series,
        Portfolio $portfolio
    ): JsonResponse {
        Gate::authorize('view', $portfolio);

        $metrics = AssetMetric::availableMetrics();

        $validated = Validator::make($request->query(), [
            'metric' => ['required', 'string', Rule::in($metrics)],
            'granularity' => ['nullable', 'string', Rule::in(MetricSeriesBuilder::GRANULARITIES)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ], [
            'metric.in' => 'Unknown metric. Expected one of: '.implode(', ', $metrics).'.',
            'granularity.in' => 'Unknown granularity. Expected one of: '.implode(', ', MetricSeriesBuilder::GRANULARITIES).'.',
        ])->validate();

        $metric = $validated['metric'];
        $granularity = $validated['granularity'] ?? 'month';

        // Resolved before the guard: without explicit bounds the range comes
        // from the portfolio's own data, and it is that resolved range whose
        // width has to be checked.
        [$from, $to] = $builder->resolveRange($portfolio, $metric, $validated['from'] ?? null, $validated['to'] ?? null);

        if ($series->countPoints($from, $to, $granularity) > MetricSeriesBuilder::MAX_POINTS) {
            throw ValidationException::withMessages([
                'granularity' => 'The requested range is too wide for this granularity; narrow the range or ask for months.',
            ]);
        }

        return response()->json([
            'data' => $builder->build($portfolio, $metric, $granularity, $from, $to),
        ]);
    }
}
