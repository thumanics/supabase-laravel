<?php

namespace App\Services\Metrics;

use App\Models\Asset;
use App\Models\AssetMetric;
use Carbon\CarbonImmutable;

/**
 * Builds the chart-ready "realised versus expected" series a dashboard draws.
 *
 * The realised side is the stored measurements rolled up with the aggregation
 * the metric declares in config/assets.php (`sum` for energy and money, `avg`
 * for a rate). The expected side is the asset's annual target prorated over
 * each period by its share of days in the year, so a 31-day month and a 28-day
 * month are never compared to the same target.
 *
 * `$metric` and `$granularity` are trusted here: the controller checks them
 * against allow-lists before this class ever sees them.
 */
class MetricSeriesBuilder
{
    public const GRANULARITIES = ['day', 'month'];

    /**
     * Metrics that have an annual target on the asset. Anything else charts
     * without an expected line rather than inventing one.
     */
    private const EXPECTED_COLUMNS = [
        'production' => 'expected_annual_production',
        'revenue' => 'expected_annual_revenue',
    ];

    /**
     * Guard against a day-granularity request over a decade: the series is
     * continuous, so the number of points is bounded by the range, not by the
     * data.
     */
    public const MAX_POINTS = 3700;

    /**
     * @return array{
     *     asset: array{id: int, name: string, slug: string|null, unit: string|null},
     *     metric: string,
     *     granularity: string,
     *     from: string,
     *     to: string,
     *     aggregation: string,
     *     points: list<array{period: string, value: float|null, expected: float|null}>,
     *     totals: array{value: float|null, expected: float|null, achievement_rate: float|null}
     * }
     */
    public function build(Asset $asset, string $metric, string $granularity, ?string $from, ?string $to): array
    {
        [$start, $end] = $this->resolveRange($asset, $metric, $from, $to);

        $aggregation = AssetMetric::aggregationFor($metric);

        $measurements = AssetMetric::query()
            ->where('asset_id', $asset->id)
            ->forMetric($metric)
            ->whereBetween('measured_on', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->orderBy('measured_on')
            ->get(['measured_on', 'value']);

        $buckets = [];

        foreach ($measurements as $measurement) {
            $key = $this->periodKey(CarbonImmutable::parse($measurement->measured_on), $granularity);
            $buckets[$key][] = (float) $measurement->value;
        }

        $annual = $this->annualTarget($asset, $metric);

        $points = [];
        $expectedTotal = $annual === null ? null : 0.0;
        $allValues = [];

        foreach ($this->periods($start, $end, $granularity) as [$key, $days, $year]) {
            $values = $buckets[$key] ?? [];
            $allValues = array_merge($allValues, $values);

            $expected = $annual === null
                ? null
                : round($annual * $days / $this->daysInYear($year), 4);

            if ($expected !== null) {
                $expectedTotal += $expected;
            }

            $points[] = [
                'period' => $key,
                'value' => $this->aggregate($values, $aggregation),
                'expected' => $expected,
            ];
        }

        $totalValue = $this->aggregate($allValues, $aggregation);
        $expectedTotal = $expectedTotal === null ? null : round($expectedTotal, 4);

        return [
            'asset' => [
                'id' => (int) $asset->id,
                'name' => (string) $asset->name,
                'slug' => $asset->slug,
                'unit' => AssetMetric::unitFor($metric, $asset),
            ],
            'metric' => $metric,
            'granularity' => $granularity,
            'from' => $start->format('Y-m-d'),
            'to' => $end->format('Y-m-d'),
            'aggregation' => $aggregation,
            'points' => $points,
            'totals' => [
                'value' => $totalValue,
                'expected' => $expectedTotal,
                'achievement_rate' => $this->achievementRate($totalValue, $expectedTotal),
            ],
        ];
    }

    /**
     * How many points a range would produce, so the controller can refuse an
     * unreasonable one with a 422 instead of building it.
     */
    public function countPoints(?string $from, ?string $to, string $granularity): int
    {
        if ($from === null || $to === null) {
            return 0;
        }

        $start = CarbonImmutable::parse($from)->startOfDay();
        $end = CarbonImmutable::parse($to)->startOfDay();

        if ($end < $start) {
            return 0;
        }

        return $granularity === 'day'
            ? (int) $start->diffInDays($end) + 1
            : (int) $start->startOfMonth()->diffInMonths($end->startOfMonth()) + 1;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function resolveRange(Asset $asset, string $metric, ?string $from, ?string $to): array
    {
        $bounds = null;

        if ($from === null || $to === null) {
            $bounds = AssetMetric::query()
                ->where('asset_id', $asset->id)
                ->forMetric($metric)
                ->selectRaw('MIN(measured_on) as first_day, MAX(measured_on) as last_day')
                ->first();
        }

        $start = $from !== null
            ? CarbonImmutable::parse($from)
            : ($bounds?->first_day !== null ? CarbonImmutable::parse($bounds->first_day) : CarbonImmutable::now()->startOfYear());

        $end = $to !== null
            ? CarbonImmutable::parse($to)
            : ($bounds?->last_day !== null ? CarbonImmutable::parse($bounds->last_day) : CarbonImmutable::now());

        $start = $start->startOfDay();
        $end = $end->startOfDay();

        return $end < $start ? [$start, $start] : [$start, $end];
    }

    /**
     * @return list<array{0: string, 1: int, 2: int}> period key, days inside the range, year
     */
    private function periods(CarbonImmutable $start, CarbonImmutable $end, string $granularity): array
    {
        $periods = [];

        if ($granularity === 'day') {
            for ($cursor = $start; $cursor <= $end; $cursor = $cursor->addDay()) {
                $periods[] = [$cursor->format('Y-m-d'), 1, $cursor->year];
            }

            return $periods;
        }

        for ($cursor = $start->startOfMonth(); $cursor <= $end; $cursor = $cursor->addMonth()->startOfMonth()) {
            $periodStart = $cursor->max($start);
            $periodEnd = $cursor->endOfMonth()->startOfDay()->min($end);

            $periods[] = [
                $cursor->format('Y-m'),
                (int) $periodStart->diffInDays($periodEnd) + 1,
                $cursor->year,
            ];
        }

        return $periods;
    }

    private function periodKey(CarbonImmutable $date, string $granularity): string
    {
        return $granularity === 'day' ? $date->format('Y-m-d') : $date->format('Y-m');
    }

    /**
     * @param  list<float>  $values
     */
    private function aggregate(array $values, string $aggregation): ?float
    {
        if ($values === []) {
            return $aggregation === 'avg' ? null : 0.0;
        }

        $result = $aggregation === 'avg'
            ? array_sum($values) / count($values)
            : array_sum($values);

        return round($result, 4);
    }

    private function annualTarget(Asset $asset, string $metric): ?float
    {
        $column = self::EXPECTED_COLUMNS[$metric] ?? null;

        if ($column === null) {
            return null;
        }

        $value = $asset->getAttribute($column);

        return $value === null ? null : (float) $value;
    }

    private function daysInYear(int $year): int
    {
        return CarbonImmutable::create($year, 1, 1)->isLeapYear() ? 366 : 365;
    }

    private function achievementRate(?float $value, ?float $expected): ?float
    {
        if ($value === null || $expected === null || abs($expected) < 1e-9) {
            return null;
        }

        return round($value / $expected * 100, 1);
    }
}
