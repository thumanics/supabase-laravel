<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Studio\Alerts\AlertEvaluator;
use App\Services\Studio\DatabaseProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * GET /api/health: a public answer for external uptime monitors.
 *
 * {status: ok|degraded|down, checks: {database, cache, queue, scheduler,
 * storage}, time}. Each check is `ok`, `fail` or `unknown`; nothing else is
 * said (no version, host, count or error text). `down` (HTTP 503): the
 * database or the cache fails; `degraded` (200): another check fails.
 * Every check is cheap and bounded: one `select 1` with a one second
 * statement timeout, one cache round trip, one count of waiting jobs, the
 * heartbeat that `alerts:evaluate` leaves in the cache (stale after
 * studio.alerts.heartbeat_max_age seconds, 180 by default) and the
 * writability of the local storage directory. Not recorded in the API
 * metrics (route name `health`, see studio.reports.ignored_routes).
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->guard(fn (): bool => $this->database()),
            'cache' => $this->guard(fn (): bool => $this->cache()),
            'queue' => $this->guard(fn (): ?bool => $this->queue()),
            'scheduler' => $this->guard(fn (): bool => $this->scheduler()),
            'storage' => $this->guard(fn (): bool => $this->storage()),
        ];

        $status = match (true) {
            $checks['database'] === 'fail' || $checks['cache'] === 'fail' => 'down',
            in_array('fail', $checks, true) => 'degraded',
            default => 'ok',
        };

        return new JsonResponse(
            ['status' => $status, 'checks' => $checks, 'time' => now()->toIso8601String()],
            $status === 'down' ? 503 : 200,
            ['Cache-Control' => 'no-store'],
        );
    }

    /**
     * @param  callable(): (bool|null)  $check
     */
    private function guard(callable $check): string
    {
        try {
            return match ($check()) {
                true => 'ok',
                null => 'unknown',
                default => 'fail',
            };
        } catch (Throwable) {
            return 'fail';
        }
    }

    private function database(): bool
    {
        return app(DatabaseProbe::class)->rows('select 1 as ok', [], 1000) !== [];
    }

    private function cache(): bool
    {
        $key = 'health.ping';
        Cache::put($key, 'pong', 10);

        return Cache::get($key) === 'pong';
    }

    /**
     * With the database driver a worker is detectable: the oldest job that
     * waits (not reserved, available) must not be older than
     * studio.alerts.queue_stale_minutes. Other drivers: unknown.
     */
    private function queue(): ?bool
    {
        $connection = (string) config('queue.default');

        if (config("queue.connections.{$connection}.driver") !== 'database') {
            return null;
        }

        $oldest = DB::table((string) config("queue.connections.{$connection}.table", 'jobs'))
            ->whereNull('reserved_at')
            ->min('available_at');

        if ($oldest === null) {
            return true;
        }

        $stale = max(1, (int) config('studio.alerts.queue_stale_minutes', 10));

        return Carbon::createFromTimestamp((int) $oldest)->diffInMinutes(now(), false) < $stale;
    }

    private function scheduler(): bool
    {
        $last = Cache::get(AlertEvaluator::HEARTBEAT_KEY);

        return is_numeric($last) && (now()->getTimestamp() - (int) $last) < max(60, (int) config('studio.alerts.heartbeat_max_age', 180));
    }

    private function storage(): bool
    {
        return is_dir(storage_path('logs')) && is_writable(storage_path('logs'));
    }
}
