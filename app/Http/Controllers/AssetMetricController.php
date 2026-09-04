<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssetMetricRequest;
use App\Http\Resources\AssetMetricResource;
use App\Http\Resources\Collections\AssetMetricCollection;
use App\Models\AssetMetric;
use App\Policies\AssetMetricPolicy;
use App\Services\Metrics\AssetLocator;
use App\Services\Metrics\MetricSeriesBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;

/**
 * The measurement series.
 *
 * Reads are open to any authenticated account (AssetMetricPolicy); creating or
 * correcting a point by hand is administration, exactly like uploading a file.
 * The chart endpoint lives here too and is declared BEFORE the Orion resource
 * in routes/api.php.
 */
class AssetMetricController extends Controller
{
    protected $model = AssetMetric::class;

    protected $policy = AssetMetricPolicy::class;

    protected $resource = AssetMetricResource::class;

    protected $collectionResource = AssetMetricCollection::class;

    protected $request = AssetMetricRequest::class;

    public function limit(): int
    {
        return config('app.limit_pagination');
    }

    public function maxLimit(): int
    {
        return config('app.max_pagination');
    }

    public function searchableBy(): array
    {
        return ['metric', 'source', 'unit'];
    }

    public function sortableBy(): array
    {
        return ['measured_on', 'value'];
    }

    public function filterableBy(): array
    {
        return ['asset_id', 'metric', 'source', 'measured_on'];
    }

    public function includes(): array
    {
        return ['asset'];
    }

    /**
     * A series with no explicit order is meaningless, so the newest day wins by
     * default. An explicit `sort` descriptor (search endpoint) still overrides
     * it, because it is applied by Orion after this.
     */
    protected function buildFetchQuery(Request $request, array $requestedRelations): Builder
    {
        $query = parent::buildFetchQuery($request, $requestedRelations);

        if ($request->get('sort', []) === []) {
            $query->orderByDesc('measured_on')->orderByDesc('id');
        }

        return $query;
    }

    /**
     * Manual entry carries its author and, unless the caller says otherwise,
     * the metric's declared unit — provenance is never left to chance.
     */
    protected function performStore(Request $request, Model $entity, array $attributes): void
    {
        $this->performFill($request, $entity, $attributes);

        $entity->created_by = $request->user()?->id;

        if (blank($entity->source)) {
            $entity->source = 'manual';
        }

        if (blank($entity->unit)) {
            $entity->unit = AssetMetric::unitFor((string) $entity->metric, $entity->asset()->first());
        }

        $entity->save();
    }

    /**
     * GET /api/assets/{asset}/metrics/series
     *
     * `metric` and `granularity` are checked against allow-lists built from
     * config/assets.php before anything reaches the query; neither is ever
     * interpolated into SQL.
     */
    public function series(HttpRequest $request, MetricSeriesBuilder $builder, string $asset): JsonResponse
    {
        $target = AssetLocator::find($asset);

        if ($target === null) {
            return response()->json(['message' => 'Unknown asset.'], 404);
        }

        $validated = Validator::make($request->query(), [
            'metric' => ['required', 'string', Rule::in(AssetMetric::availableMetrics())],
            'granularity' => ['nullable', 'string', Rule::in(MetricSeriesBuilder::GRANULARITIES)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ], [
            'metric.in' => 'Unknown metric. Expected one of: '.implode(', ', AssetMetric::availableMetrics()).'.',
            'granularity.in' => 'Unknown granularity. Expected one of: '.implode(', ', MetricSeriesBuilder::GRANULARITIES).'.',
        ])->validate();

        $granularity = $validated['granularity'] ?? 'month';
        $from = $validated['from'] ?? null;
        $to = $validated['to'] ?? null;

        if ($builder->countPoints($from, $to, $granularity) > MetricSeriesBuilder::MAX_POINTS) {
            throw ValidationException::withMessages([
                'granularity' => 'The requested range is too wide for this granularity; narrow the range or ask for months.',
            ]);
        }

        return response()->json([
            'data' => $builder->build($target, $validated['metric'], $granularity, $from, $to),
        ]);
    }
}
