<?php

namespace App\Services\Reports;

use App\Models\Asset;
use App\Models\AssetMetric;
use App\Models\MetricImport;
use App\Models\Portfolio;
use App\Services\Metrics\MetricSeriesBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Assembles the figures of an investor report.
 *
 * Pure: it reads the database and returns an array. No PDF, no HTTP, no writes
 * — which is what makes the numbers testable on their own and what lets the job
 * freeze the result on the row.
 *
 * The per-asset maths is NOT reimplemented here: every series comes from
 * MetricSeriesBuilder, so the report and the dashboards can never disagree on
 * what "expected" means. This class only rolls the assets up to the portfolio,
 * using the aggregation each metric declares in config/assets.php (a sum for
 * energy and money, a mean for a rate).
 */
class PortfolioReportBuilder
{
    public function __construct(private readonly MetricSeriesBuilder $series) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Portfolio $portfolio, ReportPeriod $period): array
    {
        /** @var Collection<int, Asset> $assets */
        $assets = $portfolio->assets()->orderBy('name')->get();
        $assetIds = $assets->pluck('id')->all();

        $metrics = array_values(array_filter(
            (array) config('assets.reports.metrics', []),
            fn ($metric): bool => is_string($metric) && AssetMetric::definitionFor($metric) !== null,
        ));

        $primaryMetric = $metrics[0] ?? 'production';

        $seriesByAsset = [];

        foreach ($assets as $asset) {
            foreach ($metrics as $metric) {
                $seriesByAsset[$asset->id][$metric] = $this->series->build(
                    $asset,
                    $metric,
                    'month',
                    $period->startDate(),
                    $period->endDate(),
                );
            }
        }

        $activity = $this->activityByAsset($assetIds, $period);

        return [
            'generated_at' => CarbonImmutable::now()->toIso8601String(),
            'portfolio' => [
                'id' => (int) $portfolio->id,
                'name' => (string) $portfolio->name,
                'slug' => $portfolio->slug,
                'manager' => $portfolio->manager,
                'currency' => $portfolio->currency,
            ],
            'period' => [
                'type' => $period->type,
                'label' => $period->label(),
                'kind_label' => $period->kindLabel(),
                'start' => $period->startDate(),
                'end' => $period->endDate(),
                'days' => $period->days(),
            ],
            'metrics' => $this->metricBlocks($portfolio, $metrics, $seriesByAsset),
            'assets' => $this->assetRows($assets, $primaryMetric, $seriesByAsset, $activity),
            'primary_metric' => $primaryMetric,
            'data_quality' => $this->dataQuality($assets, $assetIds, $period, $activity),
        ] + $this->alertsSection($assetIds);
    }

    /**
     * One block per reported metric: what the portfolio realised, what it was
     * expected to, the achievement rate and the monthly points behind them.
     *
     * @param  list<string>  $metrics
     * @param  array<int, array<string, array<string, mixed>>>  $seriesByAsset
     * @return list<array<string, mixed>>
     */
    private function metricBlocks(Portfolio $portfolio, array $metrics, array $seriesByAsset): array
    {
        $blocks = [];

        foreach ($metrics as $metric) {
            $aggregation = AssetMetric::aggregationFor($metric);

            $valuesByPeriod = [];
            $expectedByPeriod = [];
            $assetTotals = [];
            $assetExpected = [];

            foreach ($seriesByAsset as $perMetric) {
                $series = $perMetric[$metric] ?? null;

                if ($series === null) {
                    continue;
                }

                foreach ($series['points'] as $point) {
                    if ($point['value'] !== null) {
                        $valuesByPeriod[$point['period']][] = (float) $point['value'];
                    }

                    if ($point['expected'] !== null) {
                        $expectedByPeriod[$point['period']] = ($expectedByPeriod[$point['period']] ?? 0.0) + (float) $point['expected'];
                    }
                }

                if ($series['totals']['value'] !== null) {
                    $assetTotals[] = (float) $series['totals']['value'];
                }

                if ($series['totals']['expected'] !== null) {
                    $assetExpected[] = (float) $series['totals']['expected'];
                }
            }

            $points = [];

            foreach ($this->periodKeys($seriesByAsset, $metric) as $key) {
                $points[] = [
                    'period' => $key,
                    'value' => $this->rollUp($valuesByPeriod[$key] ?? [], $aggregation),
                    'expected' => array_key_exists($key, $expectedByPeriod) ? round($expectedByPeriod[$key], 4) : null,
                ];
            }

            $total = $this->rollUp($assetTotals, $aggregation);
            $expected = $assetExpected === [] ? null : round(array_sum($assetExpected), 4);

            $blocks[] = [
                'metric' => $metric,
                'label' => $this->metricLabel($metric),
                'unit' => $this->unitFor($metric, $portfolio),
                'aggregation' => $aggregation,
                'value' => $total,
                'expected' => $expected,
                'achievement_rate' => $this->achievementRate($total, $expected),
                'points' => $points,
            ];
        }

        return $blocks;
    }

    /**
     * The month keys of the period. Every asset series was built over the same
     * bounds, so the first one carries them all; an empty portfolio yields none.
     *
     * @param  array<int, array<string, array<string, mixed>>>  $seriesByAsset
     * @return list<string>
     */
    private function periodKeys(array $seriesByAsset, string $metric): array
    {
        foreach ($seriesByAsset as $perMetric) {
            if (isset($perMetric[$metric])) {
                return array_map(
                    fn (array $point): string => (string) $point['period'],
                    $perMetric[$metric]['points'],
                );
            }
        }

        return [];
    }

    /**
     * @param  Collection<int, Asset>  $assets
     * @param  array<int, array<string, array<string, mixed>>>  $seriesByAsset
     * @param  array<int, array{measurements: int, last_measurement_on: string|null}>  $activity
     * @return list<array<string, mixed>>
     */
    private function assetRows($assets, string $primaryMetric, array $seriesByAsset, array $activity): array
    {
        $rows = [];

        foreach ($assets as $asset) {
            $series = $seriesByAsset[$asset->id][$primaryMetric] ?? null;

            $rows[] = [
                'id' => (int) $asset->id,
                'name' => (string) $asset->name,
                'reference' => $asset->reference,
                'type' => $asset->type,
                'status' => $asset->status,
                'capacity_value' => $asset->capacity_value === null ? null : (float) $asset->capacity_value,
                'capacity_unit' => $asset->resolvedCapacityUnit(),
                'value' => $series['totals']['value'] ?? null,
                'expected' => $series['totals']['expected'] ?? null,
                'achievement_rate' => $series['totals']['achievement_rate'] ?? null,
                'measurements' => $activity[$asset->id]['measurements'] ?? 0,
                'last_measurement_on' => $activity[$asset->id]['last_measurement_on'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * What the figures rest on. A fund reading a report must be able to tell an
     * honest zero from an operator who simply stopped sending anything.
     *
     * `silent` counts only the assets a status makes accountable
     * (config assets.measuring_statuses): a planned site owes no measurement.
     *
     * @param  Collection<int, Asset>  $assets
     * @param  list<int>  $assetIds
     * @param  array<int, array{measurements: int, last_measurement_on: string|null}>  $activity
     * @return array<string, mixed>
     */
    private function dataQuality($assets, array $assetIds, ReportPeriod $period, array $activity): array
    {
        $measuringStatuses = (array) config('assets.measuring_statuses', []);

        $reporting = 0;
        $silent = 0;
        $expectedToReport = 0;

        foreach ($assets as $asset) {
            $hasData = ($activity[$asset->id]['measurements'] ?? 0) > 0;

            if ($hasData) {
                $reporting++;
            }

            if (in_array((string) $asset->status, $measuringStatuses, true)) {
                $expectedToReport++;

                if (! $hasData) {
                    $silent++;
                }
            }
        }

        $measurements = array_sum(array_column($activity, 'measurements'));

        return [
            'assets_total' => $assets->count(),
            'assets_expected_to_report' => $expectedToReport,
            'assets_reporting' => $reporting,
            'assets_silent' => $silent,
            'measurements_total' => (int) $measurements,
            'imports' => $this->imports($assetIds, $period),
        ];
    }

    /**
     * The ingestion runs that actually fed the period: the distinct imports the
     * measurements inside the bounds point back at.
     *
     * @param  list<int>  $assetIds
     * @return array{count: int, last_import_at: string|null}
     */
    private function imports(array $assetIds, ReportPeriod $period): array
    {
        if ($assetIds === []) {
            return ['count' => 0, 'last_import_at' => null];
        }

        $importIds = AssetMetric::query()
            ->whereIn('asset_id', $assetIds)
            ->measuredBetween($period->startDate(), $period->endDate())
            ->whereNotNull('metric_import_id')
            ->distinct()
            ->pluck('metric_import_id')
            ->all();

        if ($importIds === []) {
            return ['count' => 0, 'last_import_at' => null];
        }

        $last = MetricImport::query()->whereIn('id', $importIds)->max('created_at');

        return [
            'count' => count($importIds),
            'last_import_at' => $last === null ? null : CarbonImmutable::parse($last)->toIso8601String(),
        ];
    }

    /**
     * How much each asset actually reported over the period, in one grouped
     * query rather than one per row.
     *
     * @param  list<int>  $assetIds
     * @return array<int, array{measurements: int, last_measurement_on: string|null}>
     */
    private function activityByAsset(array $assetIds, ReportPeriod $period): array
    {
        if ($assetIds === []) {
            return [];
        }

        $rows = AssetMetric::query()
            ->whereIn('asset_id', $assetIds)
            ->measuredBetween($period->startDate(), $period->endDate())
            ->selectRaw('asset_id, COUNT(*) as measurements, MAX(measured_on) as last_measurement_on')
            ->groupBy('asset_id')
            ->get();

        $activity = [];

        foreach ($rows as $row) {
            $activity[(int) $row->asset_id] = [
                'measurements' => (int) $row->measurements,
                'last_measurement_on' => $row->last_measurement_on === null
                    ? null
                    : CarbonImmutable::parse($row->last_measurement_on)->format('Y-m-d'),
            ];
        }

        return $activity;
    }

    /**
     * Alerting is lot 3 and may not be deployed yet. The section is omitted
     * entirely when the table is absent — a report missing a paragraph is
     * recoverable, a report that refuses to generate is not.
     *
     * The query builder is used on purpose: this lot owns no alert model and
     * must not couple itself to one.
     *
     * @param  list<int>  $assetIds
     * @return array<string, mixed>
     */
    private function alertsSection(array $assetIds): array
    {
        try {
            if (! Schema::hasTable('asset_alerts')) {
                return [];
            }

            foreach (['asset_id', 'status', 'severity'] as $column) {
                if (! Schema::hasColumn('asset_alerts', $column)) {
                    return [];
                }
            }

            $query = DB::table('asset_alerts')->where('status', 'open');

            if (Schema::hasColumn('asset_alerts', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }

            if ($assetIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('asset_id', $assetIds);
            }

            $bySeverity = $query
                ->selectRaw('severity, COUNT(*) as total')
                ->groupBy('severity')
                ->pluck('total', 'severity');

            return [
                'alerts' => [
                    'open' => (int) $bySeverity->sum(),
                    'critical' => (int) ($bySeverity['critical'] ?? 0),
                    'warning' => (int) ($bySeverity['warning'] ?? 0),
                ],
            ];
        } catch (Throwable) {
            return [];
        }
    }

    /**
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
     * The literal `currency` unit is resolved against the portfolio's reporting
     * currency, which is what an aggregate over several assets is expressed in.
     */
    private function unitFor(string $metric, Portfolio $portfolio): ?string
    {
        $unit = AssetMetric::definitionFor($metric)['unit'] ?? null;

        return $unit === 'currency' ? $portfolio->currency : $unit;
    }

    private function metricLabel(string $metric): string
    {
        return match ($metric) {
            'production' => 'Production',
            'consumption' => 'Consommation',
            'availability' => 'Disponibilité',
            'revenue' => 'Revenus',
            'opex' => 'Charges d’exploitation',
            'downtime' => 'Indisponibilité',
            default => ucfirst(str_replace('_', ' ', $metric)),
        };
    }
}
