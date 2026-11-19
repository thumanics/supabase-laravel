<?php

declare(strict_types=1);

namespace App\Services\Studio\Reports;

use App\Services\Studio\DatabaseProbe;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The API traffic of a period, read from studio_metric_buckets: a series
 * (per minute for 1 h, per hour otherwise), totals with the error rates and
 * the estimated p50 / p95 latency, and the top routes.
 */
class TrafficReport
{
    /** Period => [slots, seconds per slot, unit of the slot]. */
    public const PERIODS = [
        '1h' => [60, 60, 'minute'],
        '24h' => [24, 3600, 'hour'],
        '7d' => [168, 3600, 'hour'],
    ];

    private const TOP = 10;

    private const T_FORMAT = 'YYYY-MM-DD"T"HH24:MI:SS"Z"';

    /**
     * @return array<string, mixed>
     */
    public function report(string $period): array
    {
        [$slots, $step, $unit] = self::PERIODS[$period] ?? self::PERIODS['24h'];

        $now = now()->utc();
        $current = $now->copy()->startOfMinute();
        if ($unit === 'hour') {
            $current = $now->copy()->startOfHour();
        }
        $start = $current->copy()->subSeconds($step * ($slots - 1));

        return [
            'enabled' => (bool) config('studio.reports.enabled', true),
            'granularity' => $unit,
            'since' => $start->toIso8601ZuluString(),
            'totals' => $this->totals($start, $slots * $step / 60),
            'series' => $this->series($start, $slots, $step, $unit),
            'top' => $this->routes($start),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function totals(Carbon $since, float $minutes): array
    {
        $rows = DB::select(
            'select b.status_class, sum(b.count) as requests, sum(b.sum_ms) as sum_ms, '.$this->binSums().
            ' from studio_metric_buckets b where b.bucket_start >= ? group by b.status_class',
            [$since->format('Y-m-d H:i:sP')],
        );

        $bins = array_fill(0, LatencyHistogram::BINS, 0);
        $classes = [2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $sum = 0;

        foreach ($rows as $row) {
            $classes[(int) $row->status_class] = (int) $row->requests;
            $sum += (int) $row->sum_ms;
            foreach (LatencyHistogram::columns() as $bin => $column) {
                $bins[$bin] += (int) $row->{$column};
            }
        }

        $requests = array_sum($classes);

        return [
            'requests' => $requests,
            'requests_per_minute' => round($requests / max(1.0, $minutes), 2),
            'status' => ['2xx' => $classes[2], '3xx' => $classes[3], '4xx' => $classes[4], '5xx' => $classes[5]],
            'error_rate_4xx' => $requests > 0 ? round($classes[4] * 100 / $requests, 2) : 0.0,
            'error_rate_5xx' => $requests > 0 ? round($classes[5] * 100 / $requests, 2) : 0.0,
            'avg_ms' => $requests > 0 ? round($sum / $requests, 1) : null,
            'p50_ms' => LatencyHistogram::quantile($bins, 0.5),
            'p95_ms' => LatencyHistogram::quantile($bins, 0.95),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function series(Carbon $start, int $slots, int $step, string $unit): array
    {
        $rows = DB::select(
            "select to_char(date_trunc('{$unit}', b.bucket_start at time zone 'UTC'), '".self::T_FORMAT."') as t, ".
            'sum(b.count) as requests, '.
            'sum(b.count) filter (where b.status_class = 4) as errors_4xx, '.
            'sum(b.count) filter (where b.status_class = 5) as errors_5xx, '.
            'sum(b.sum_ms) as sum_ms, '.$this->binSums().
            ' from studio_metric_buckets b where b.bucket_start >= ? group by 1',
            [$start->format('Y-m-d H:i:sP')],
        );

        $byTime = [];
        foreach ($rows as $row) {
            $byTime[(string) $row->t] = $row;
        }

        $series = [];
        for ($slot = 0; $slot < $slots; $slot++) {
            $time = $start->copy()->addSeconds($step * $slot)->toIso8601ZuluString();
            $row = $byTime[$time] ?? null;
            $bins = $row === null ? [] : array_map(static fn (string $column): int => (int) $row->{$column}, LatencyHistogram::columns());
            $requests = $row === null ? 0 : (int) $row->requests;

            $series[] = [
                't' => $time,
                'requests' => $requests,
                'errors_4xx' => $row === null ? 0 : (int) $row->errors_4xx,
                'errors_5xx' => $row === null ? 0 : (int) $row->errors_5xx,
                'p50_ms' => LatencyHistogram::quantile($bins, 0.5),
                'p95_ms' => LatencyHistogram::quantile($bins, 0.95),
                'avg_ms' => $requests > 0 ? round((int) $row->sum_ms / $requests, 1) : null,
            ];
        }

        return $series;
    }

    /**
     * @return array{by_count: list<array<string, mixed>>, by_p95: list<array<string, mixed>>, errors_5xx: list<array<string, mixed>>}
     */
    private function routes(Carbon $since): array
    {
        $rows = DB::select(
            'select b.route, sum(b.count) as requests, '.
            'sum(b.count) filter (where b.status_class = 4) as errors_4xx, '.
            'sum(b.count) filter (where b.status_class = 5) as errors_5xx, '.
            'sum(b.sum_ms) as sum_ms, '.$this->binSums().
            ' from studio_metric_buckets b where b.bucket_start >= ? group by b.route',
            [$since->format('Y-m-d H:i:sP')],
        );

        $routes = array_map(static function (object $row): array {
            $bins = array_map(static fn (string $column): int => (int) $row->{$column}, LatencyHistogram::columns());
            $requests = (int) $row->requests;

            return [
                'route' => (string) DatabaseProbe::clean((string) $row->route),
                'requests' => $requests,
                'errors_4xx' => (int) $row->errors_4xx,
                'errors_5xx' => (int) $row->errors_5xx,
                'avg_ms' => $requests > 0 ? round((int) $row->sum_ms / $requests, 1) : null,
                'p95_ms' => LatencyHistogram::quantile($bins, 0.95),
            ];
        }, $rows);

        $sorted = static function (array $list, string $key): array {
            usort($list, static fn (array $a, array $b): int => [$b[$key] ?? 0, $a['route']] <=> [$a[$key] ?? 0, $b['route']]);

            return array_slice($list, 0, self::TOP);
        };

        return [
            'by_count' => $sorted($routes, 'requests'),
            'by_p95' => $sorted(array_values(array_filter($routes, static fn (array $route): bool => $route['p95_ms'] !== null)), 'p95_ms'),
            'errors_5xx' => $sorted(array_values(array_filter($routes, static fn (array $route): bool => $route['errors_5xx'] > 0)), 'errors_5xx'),
        ];
    }

    private function binSums(): string
    {
        return implode(', ', array_map(static fn (string $column): string => "sum(b.{$column}) as {$column}", LatencyHistogram::columns()));
    }
}
