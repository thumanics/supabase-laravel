<?php

declare(strict_types=1);

namespace App\Services\Studio\Reports;

/**
 * The fixed latency histogram of studio_metric_buckets: BINS columns
 * `lat_0` .. `lat_9`, the first BINS - 1 of them bounded above by
 * config studio.reports.latency_bounds_ms (a duration falls in the first
 * bucket whose bound it does not exceed), the last one unbounded.
 */
final class LatencyHistogram
{
    public const BINS = 10;

    /**
     * Upper bounds in milliseconds, ascending, BINS - 1 at most.
     *
     * @return list<float>
     */
    public static function bounds(): array
    {
        $bounds = array_map('floatval', array_values((array) config('studio.reports.latency_bounds_ms', [])));
        sort($bounds);

        return array_slice($bounds, 0, self::BINS - 1);
    }

    public static function bin(float $milliseconds): int
    {
        foreach (self::bounds() as $index => $bound) {
            if ($milliseconds <= $bound) {
                return $index;
            }
        }

        return count(self::bounds());
    }

    /**
     * @return list<string>
     */
    public static function columns(): array
    {
        return array_map(static fn (int $bin): string => 'lat_'.$bin, range(0, self::BINS - 1));
    }

    /**
     * An estimate of the quantile `$quantile` (0..1) in milliseconds, by
     * interpolating inside the bucket that holds it; null without a sample.
     * The unbounded bucket answers its lower bound.
     *
     * @param  array<int, int|float|string>  $counts  samples per bucket
     */
    public static function quantile(array $counts, float $quantile): ?float
    {
        $counts = array_map('intval', array_values($counts));
        $total = array_sum($counts);
        if ($total <= 0) {
            return null;
        }

        $bounds = self::bounds();
        $target = max(0.0, min(1.0, $quantile)) * $total;
        $before = 0;

        foreach ($counts as $index => $count) {
            if ($count > 0 && $before + $count >= $target) {
                $lower = $index === 0 ? 0.0 : ($bounds[$index - 1] ?? end($bounds) ?: 0.0);
                if (! isset($bounds[$index])) {
                    return round($lower, 1);
                }

                return round($lower + ($bounds[$index] - $lower) * (($target - $before) / $count), 1);
            }
            $before += $count;
        }

        return null;
    }
}
