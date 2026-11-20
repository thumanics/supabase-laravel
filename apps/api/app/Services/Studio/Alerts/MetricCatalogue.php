<?php

declare(strict_types=1);

namespace App\Services\Studio\Alerts;

/**
 * The fixed catalogue of the metrics a rule can judge: key => unit, whether
 * the window matters (the value is computed over the last N minutes) and
 * the group shown in the picker.
 */
final class MetricCatalogue
{
    /**
     * @return array<string, array{unit: string, windowed: bool, group: string}>
     */
    public static function all(): array
    {
        return [
            'api_5xx_rate' => ['unit' => '%', 'windowed' => true, 'group' => 'api'],
            'api_4xx_rate' => ['unit' => '%', 'windowed' => true, 'group' => 'api'],
            'api_p95_latency_ms' => ['unit' => 'ms', 'windowed' => true, 'group' => 'api'],
            'api_requests_per_minute' => ['unit' => 'req/min', 'windowed' => true, 'group' => 'api'],
            'db_connections_percent' => ['unit' => '%', 'windowed' => false, 'group' => 'database'],
            'db_cache_hit_percent' => ['unit' => '%', 'windowed' => false, 'group' => 'database'],
            'db_size_gb' => ['unit' => 'GB', 'windowed' => false, 'group' => 'database'],
            'db_deadlocks' => ['unit' => '', 'windowed' => true, 'group' => 'database'],
            'failed_jobs' => ['unit' => '', 'windowed' => true, 'group' => 'jobs'],
            'pending_jobs_max' => ['unit' => '', 'windowed' => false, 'group' => 'jobs'],
            'replica_lag_seconds' => ['unit' => 's', 'windowed' => false, 'group' => 'database'],
            'backup_age_hours' => ['unit' => 'h', 'windowed' => false, 'group' => 'database'],
            'log_drain_failures' => ['unit' => '', 'windowed' => false, 'group' => 'platform'],
            'realtime_outbox_pending' => ['unit' => '', 'windowed' => false, 'group' => 'platform'],
            'sms_failure_rate' => ['unit' => '%', 'windowed' => true, 'group' => 'platform'],
            'sms_gateway_offline_minutes' => ['unit' => 'min', 'windowed' => false, 'group' => 'platform'],
            'payment_failure_rate' => ['unit' => '%', 'windowed' => true, 'group' => 'platform'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::all());
    }
}
