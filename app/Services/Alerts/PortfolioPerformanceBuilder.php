<?php

namespace App\Services\Alerts;

use App\Models\Asset;
use App\Models\AssetAlert;
use App\Models\AssetMetric;
use App\Models\Portfolio;
use App\Services\Metrics\MetricSeriesBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The consolidated view a fund manager opens on: one metric, one portfolio,
 * realised against expected, and which assets are dragging the number down.
 *
 * Per-asset series come from MetricSeriesBuilder — the proration of an annual
 * target over a period lives there and is not restated here. What this class
 * adds is the consolidation:
 *
 *  - the RANGE is resolved once, at portfolio level, and the same explicit
 *    `from`/`to` are handed to every asset. Letting each asset resolve its own
 *    range (which the series builder does when asked for one) would give
 *    assets different period lists and make the portfolio points unaddable.
 *  - the roll-up across assets follows the metric's own aggregation: energy and
 *    money ADD UP across a portfolio, a rate is AVERAGED. Summing availability
 *    over four sites would produce 400%.
 *
 * `$metric` and `$granularity` are trusted here: the controller checks them
 * against allow-lists before this class ever sees them.
 */
class PortfolioPerformanceBuilder
{
    public function __construct(private readonly MetricSeriesBuilder $series) {}

    /**
     * The range the whole portfolio is charted over.
     *
     * Explicit bounds are returned untouched; otherwise the first and last day
     * the portfolio reported this metric are used, falling back to "this year
     * so far" when it never reported anything. Exposed so the controller can
     * refuse an unreasonable number of points BEFORE anything is built.
     *
     * @return array{0: string, 1: string}
     */
    public function resolveRange(Portfolio $portfolio, string $metric, ?string $from, ?string $to): array
    {
        if ($from !== null && $to !== null) {
            $start = CarbonImmutable::parse($from)->startOfDay();
            $end = CarbonImmutable::parse($to)->startOfDay();

            return $end < $start
                ? [$start->format('Y-m-d'), $start->format('Y-m-d')]
                : [$start->format('Y-m-d'), $end->format('Y-m-d')];
        }

        $bounds = AssetMetric::query()
            ->whereIn('asset_id', Asset::query()->where('portfolio_id', $portfolio->id)->select('id'))
            ->forMetric($metric)
            ->selectRaw('MIN(measured_on) as first_day, MAX(measured_on) as last_day')
            ->first();

        $start = $from !== null
            ? CarbonImmutable::parse($from)
            : ($bounds?->first_day !== null ? CarbonImmutable::parse($bounds->first_day) : CarbonImmutable::now()->startOfYear());

        $end = $to !== null
            ? CarbonImmutable::parse($to)
            : ($bounds?->last_day !== null ? CarbonImmutable::parse($bounds->last_day) : CarbonImmutable::now());

        $start = $start->startOfDay();
        $end = $end->startOfDay();

        if ($end < $start) {
            $end = $start;
        }

        return [$start->format('Y-m-d'), $end->format('Y-m-d')];
    }

    /**
     * @return array{
     *     portfolio: array{id: int, name: string, slug: string|null, currency: string|null},
     *     metric: string,
     *     granularity: string,
     *     from: string,
     *     to: string,
     *     unit: string|null,
     *     aggregation: string,
     *     totals: array{value: float|null, expected: float|null, achievement_rate: float|null},
     *     points: list<array{period: string, value: float|null, expected: float|null}>,
     *     assets: list<array<string, mixed>>,
     *     alerts: array{open: int, critical: int, warning: int}
     * }
     */
    public function build(Portfolio $portfolio, string $metric, string $granularity, ?string $from, ?string $to): array
    {
        [$start, $end] = $this->resolveRange($portfolio, $metric, $from, $to);

        $assets = Asset::query()
            ->where('portfolio_id', $portfolio->id)
            ->orderBy('name')
            ->get();

        $aggregation = AssetMetric::aggregationFor($metric);
        $lastMeasured = $this->lastMeasuredByAsset($assets->pluck('id')->all(), $metric);
        $severities = $this->liveSeverityByAsset($portfolio);

        /** @var array<string, list<float|null>> $valuesByPeriod */
        $valuesByPeriod = [];
        /** @var array<string, list<float>> $expectedByPeriod */
        $expectedByPeriod = [];
        $periodOrder = [];

        $assetRows = [];
        $assetValues = [];
        $assetExpected = [];

        foreach ($assets as $asset) {
            $series = $this->series->build($asset, $metric, $granularity, $start, $end);

            foreach ($series['points'] as $point) {
                $period = $point['period'];

                if (! array_key_exists($period, $valuesByPeriod)) {
                    $valuesByPeriod[$period] = [];
                    $expectedByPeriod[$period] = [];
                    $periodOrder[] = $period;
                }

                if ($point['value'] !== null) {
                    $valuesByPeriod[$period][] = (float) $point['value'];
                }

                if ($point['expected'] !== null) {
                    $expectedByPeriod[$period][] = (float) $point['expected'];
                }
            }

            $value = $series['totals']['value'];
            $expected = $series['totals']['expected'];

            if ($value !== null) {
                $assetValues[] = (float) $value;
            }

            if ($expected !== null) {
                $assetExpected[] = (float) $expected;
            }

            $assetRows[] = [
                'id' => (int) $asset->id,
                'name' => (string) $asset->name,
                'slug' => $asset->slug,
                'status' => $asset->status,
                'value' => $value,
                'expected' => $expected,
                'achievement_rate' => $series['totals']['achievement_rate'],
                // The worst LIVE alert (open or acknowledged) standing against
                // this asset: an acknowledged problem is still a problem, and
                // the row has to stay coloured while somebody works on it.
                'severity' => $severities[$asset->id] ?? null,
                'last_measured_on' => $lastMeasured[$asset->id] ?? null,
            ];
        }

        $points = [];

        foreach ($periodOrder as $period) {
            $points[] = [
                'period' => $period,
                'value' => $this->rollUp($valuesByPeriod[$period], $aggregation),
                'expected' => $expectedByPeriod[$period] === [] ? null : round(array_sum($expectedByPeriod[$period]), 4),
            ];
        }

        $totalValue = $this->rollUp($assetValues, $aggregation);
        $totalExpected = $assetExpected === [] ? null : round(array_sum($assetExpected), 4);

        return [
            'portfolio' => [
                'id' => (int) $portfolio->id,
                'name' => (string) $portfolio->name,
                'slug' => $portfolio->slug,
                'currency' => $portfolio->currency,
            ],
            'metric' => $metric,
            'granularity' => $granularity,
            'from' => $start,
            'to' => $end,
            'unit' => $this->unit($metric, $portfolio),
            'aggregation' => $aggregation,
            'totals' => [
                'value' => $totalValue,
                'expected' => $totalExpected,
                'achievement_rate' => $this->achievementRate($totalValue, $totalExpected),
            ],
            'points' => $points,
            'assets' => $assetRows,
            'alerts' => $this->alertCounts($portfolio),
        ];
    }

    /**
     * Energy and money add up across a portfolio; a rate is averaged over the
     * assets that actually reported. An empty bucket is 0 for a sum (nothing
     * was produced) and null for an average (nothing was measured — which is
     * not the same as "zero percent available").
     *
     * @param  list<float>  $values
     */
    private function rollUp(array $values, string $aggregation): ?float
    {
        if ($values === []) {
            return $aggregation === 'avg' ? null : 0.0;
        }

        $result = $aggregation === 'avg'
            ? array_sum($values) / count($values)
            : array_sum($values);

        return round($result, 4);
    }

    private function achievementRate(?float $value, ?float $expected): ?float
    {
        if ($value === null || $expected === null || abs($expected) < 1e-9) {
            return null;
        }

        return round($value / $expected * 100, 1);
    }

    /**
     * The metric's declared unit, with the `currency` placeholder resolved
     * against the portfolio's reporting currency.
     */
    private function unit(string $metric, Portfolio $portfolio): ?string
    {
        $unit = AssetMetric::unitFor($metric);

        return $unit === 'currency' ? $portfolio->currency : $unit;
    }

    /**
     * One grouped query rather than one per row: the last day each asset
     * reported THIS metric.
     *
     * @param  list<int>  $assetIds
     * @return array<int, string>
     */
    private function lastMeasuredByAsset(array $assetIds, string $metric): array
    {
        if ($assetIds === []) {
            return [];
        }

        return AssetMetric::query()
            ->whereIn('asset_id', $assetIds)
            ->forMetric($metric)
            ->selectRaw('asset_id, MAX(measured_on) as last_day')
            ->groupBy('asset_id')
            ->get()
            ->mapWithKeys(fn ($row): array => [
                (int) $row->asset_id => CarbonImmutable::parse($row->last_day)->format('Y-m-d'),
            ])
            ->all();
    }

    /**
     * The worst live severity standing against each asset of the portfolio, in
     * one query.
     *
     * @return array<int, string>
     */
    private function liveSeverityByAsset(Portfolio $portfolio): array
    {
        /** @var Collection<int, AssetAlert> $alerts */
        $alerts = AssetAlert::query()
            ->forPortfolio($portfolio->id)
            ->live()
            ->get(['asset_id', 'severity']);

        $worst = [];

        foreach ($alerts as $alert) {
            $assetId = (int) $alert->asset_id;
            $current = $worst[$assetId] ?? null;

            if (AssetAlert::severityRank($alert->severity) > AssetAlert::severityRank($current)) {
                $worst[$assetId] = (string) $alert->severity;
            }
        }

        return $worst;
    }

    /**
     * The badge counters. `open` counts the alerts nobody has taken in hand
     * yet (status `open`); `critical` and `warning` break those same rows down
     * by severity, so the two always add up to `open`.
     *
     * @return array{open: int, critical: int, warning: int}
     */
    private function alertCounts(Portfolio $portfolio): array
    {
        $bySeverity = AssetAlert::query()
            ->forPortfolio($portfolio->id)
            ->where('status', AssetAlert::STATUS_OPEN)
            ->selectRaw('severity, COUNT(*) as total')
            ->groupBy('severity')
            ->pluck('total', 'severity');

        $critical = (int) $bySeverity->get(AssetAlert::SEVERITY_CRITICAL, 0);
        $warning = (int) $bySeverity->get(AssetAlert::SEVERITY_WARNING, 0);

        return [
            'open' => $critical + $warning,
            'critical' => $critical,
            'warning' => $warning,
        ];
    }
}
