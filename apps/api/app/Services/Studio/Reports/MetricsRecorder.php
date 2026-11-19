<?php

declare(strict_types=1);

namespace App\Services\Studio\Reports;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;

/**
 * The traffic counters of Studio > Reports.
 *
 * record(): called after the response; it only increments counters of the
 * cache for the current minute (count, sum of the durations in ms and one
 * latency bucket, per route and status class): no query, no table.
 *
 * flush(): the command studio:metrics-flush adds the finished minutes to
 * studio_metric_buckets (`on conflict do update`, so a minute is never a
 * second row) and to the row of the epoch that holds the totals since the
 * beginning, then forgets the counters it took. The keys to look for are
 * the routes of the application times the status classes: no index to keep
 * in step between processes.
 */
class MetricsRecorder
{
    public const UNMATCHED = 'unmatched';

    public const EPOCH = '1970-01-01 00:00:00+00';

    private const KEY_TTL_SECONDS = 1800;

    private const CLASSES = [2, 3, 4, 5];

    public function enabled(): bool
    {
        return (bool) config('studio.reports.enabled', true);
    }

    /**
     * The name of the route, its URI pattern without one, `unmatched` when
     * nothing matched: never the raw path.
     */
    public function label(?Route $route): string
    {
        if ($route === null) {
            return self::UNMATCHED;
        }

        return Str::limit($route->getName() ?? $route->uri(), 191, '');
    }

    public function ignored(?Route $route): bool
    {
        if ($route === null) {
            return false;
        }

        $patterns = (array) config('studio.reports.ignored_routes', []);

        return Str::is($patterns, (string) $route->getName()) || Str::is($patterns, $route->uri());
    }

    public function recordRequest(Request $request, int $status, float $milliseconds): void
    {
        $route = $request->route();
        $route = $route instanceof Route ? $route : null;

        if (! $this->enabled() || $this->ignored($route)) {
            return;
        }

        $this->record($this->label($route), $status, $milliseconds);
    }

    public function record(string $route, int $status, float $milliseconds, ?Carbon $at = null): void
    {
        $class = intdiv($status, 100);
        if ($class < 2) {
            return;
        }
        $class = min($class, 5);

        $store = $this->store();
        $prefix = $this->prefix(($at ?? now())->copy()->startOfMinute()->getTimestamp(), $route, $class);

        $this->bump($store, $prefix.':c', 1);
        $this->bump($store, $prefix.':s', (int) max(0, round($milliseconds)));
        $this->bump($store, $prefix.':'.LatencyHistogram::bin($milliseconds), 1);
    }

    /**
     * Moves the counters of the finished minutes (the last
     * `flush_lookback_minutes`; the current one too with `$includeCurrent`)
     * into the table.
     *
     * @return array{minutes: int, rows: int, requests: int}
     */
    public function flush(bool $includeCurrent = false): array
    {
        $store = $this->store();
        $now = now()->startOfMinute();
        $lookback = max(1, (int) config('studio.reports.flush_lookback_minutes', 5));
        $routes = $this->routes();

        $rows = [];
        $totals = [];
        $requests = 0;

        for ($back = $includeCurrent ? 0 : 1; $back <= $lookback; $back++) {
            $minute = $now->copy()->subMinutes($back);

            foreach ($this->take($store, $minute->getTimestamp(), $routes) as $route => $classes) {
                foreach ($classes as $class => $cell) {
                    $rows[] = ['bucket_start' => $minute->copy()->utc()->format('Y-m-d H:i:sP'), 'route' => $route, 'status_class' => $class] + $cell;
                    $key = $route."\0".$class;
                    $totals[$key] = $this->merge($totals[$key] ?? null, $cell);
                    $requests += $cell['count'];
                }
            }
        }

        foreach ($totals as $key => $cell) {
            [$route, $class] = explode("\0", $key);
            $rows[] = ['bucket_start' => self::EPOCH, 'route' => $route, 'status_class' => (int) $class] + $cell;
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            $this->upsert($chunk);
        }

        return ['minutes' => $lookback + ($includeCurrent ? 1 : 0), 'rows' => count($rows), 'requests' => $requests];
    }

    /**
     * Deletes the minutes older than the retention (the row of the epoch,
     * that holds the totals, stays).
     */
    public function purge(): int
    {
        $cutoff = now()->subDays(max(1, (int) config('studio.reports.retention_days', 14)));

        return DB::table('studio_metric_buckets')
            ->where('bucket_start', '<', $cutoff)
            ->where('bucket_start', '>', '1970-01-02 00:00:00+00')
            ->delete();
    }

    /**
     * @return list<string>
     */
    private function routes(): array
    {
        $labels = [self::UNMATCHED];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            if (! $this->ignored($route)) {
                $labels[] = $this->label($route);
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * Reads and forgets the counters of one minute.
     *
     * @param  list<string>  $routes
     * @return array<string, array<int, array<string, int>>>
     */
    private function take(Repository $store, int $minute, array $routes): array
    {
        $byKey = [];
        foreach ($routes as $route) {
            foreach (self::CLASSES as $class) {
                $byKey[$this->prefix($minute, $route, $class).':c'] = [$route, $class];
            }
        }

        $found = [];
        foreach (array_chunk(array_keys($byKey), 500) as $keys) {
            foreach ($store->many($keys) as $key => $value) {
                if ((int) $value > 0) {
                    $found[$key] = (int) $value;
                }
            }
        }

        $taken = [];
        foreach ($found as $countKey => $count) {
            [$route, $class] = $byKey[$countKey];
            $prefix = substr($countKey, 0, -2);

            $keys = [$prefix.':s'];
            foreach (range(0, LatencyHistogram::BINS - 1) as $bin) {
                $keys[] = $prefix.':'.$bin;
            }
            $values = $store->many($keys);

            $cell = ['count' => $count, 'sum_ms' => (int) ($values[$prefix.':s'] ?? 0)];
            foreach (LatencyHistogram::columns() as $bin => $column) {
                $cell[$column] = (int) ($values[$prefix.':'.$bin] ?? 0);
            }

            $store->deleteMultiple([$countKey, ...$keys]);
            $taken[$route][$class] = $cell;
        }

        return $taken;
    }

    /**
     * @param  array<string, int>|null  $total
     * @param  array<string, int>  $cell
     * @return array<string, int>
     */
    private function merge(?array $total, array $cell): array
    {
        foreach ($cell as $column => $value) {
            $cell[$column] = $value + ($total[$column] ?? 0);
        }

        return $cell;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function upsert(array $rows): void
    {
        $additions = [];
        foreach (['count', 'sum_ms', ...LatencyHistogram::columns()] as $column) {
            $additions[$column] = DB::raw("studio_metric_buckets.{$column} + excluded.{$column}");
        }

        DB::table('studio_metric_buckets')->upsert($rows, ['bucket_start', 'route', 'status_class'], $additions);
    }

    private function store(): Repository
    {
        $name = config('studio.reports.cache_store');

        return Cache::store(is_string($name) && $name !== '' ? $name : null);
    }

    private function bump(Repository $store, string $key, int $by): void
    {
        $store->add($key, 0, self::KEY_TTL_SECONDS);
        $store->increment($key, $by);
    }

    private function prefix(int $minute, string $route, int $class): string
    {
        return 'studio:metrics:'.$minute.':'.md5($route).':'.$class;
    }
}
