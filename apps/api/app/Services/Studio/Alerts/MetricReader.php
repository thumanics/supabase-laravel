<?php

declare(strict_types=1);

namespace App\Services\Studio\Alerts;

use App\Actions\Backups\ListBackupArchives;
use App\Http\Controllers\Studio\DatabaseStatusController;
use App\Models\LogDrain;
use App\Models\Payment;
use App\Models\SmsMessage;
use App\Services\Sms\SmsHealth;
use App\Services\Sms\SmsProviders;
use App\Services\Studio\DatabaseBackups;
use App\Services\Studio\DatabaseProbe;
use App\Services\Studio\Reports\DatabaseReport;
use App\Services\Studio\Reports\JobsReport;
use App\Services\Studio\Reports\LatencyHistogram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Computes the value of a metric of the catalogue, from what Studio >
 * Reports, the database status, the backups and the log drains already
 * know. read() answers `value` (a number), `unknown` (it cannot be computed
 * now) or `na` (it does not apply here: no replica, no drain). It never
 * throws. Results are kept for the life of the instance, so a metric used by
 * several rules is computed once per run.
 */
class MetricReader
{
    public const VALUE = 'value';

    public const UNKNOWN = 'unknown';

    public const NOT_APPLICABLE = 'na';

    private const SAMPLES_KEY = 'studio.alerts.samples.';

    /** @var array<string, array{status: string, value: float|null}> */
    private array $memo = [];

    /** @var array<string, mixed>|null */
    private ?array $overview = null;

    public function __construct(
        private readonly DatabaseReport $database,
        private readonly JobsReport $jobs,
        private readonly DatabaseBackups $backups,
    ) {}

    /**
     * @return array{status: string, value: float|null}
     */
    public function read(string $metric, int $windowMinutes, bool $sample = false): array
    {
        $windowMinutes = max(1, $windowMinutes);
        $key = $metric.'|'.$windowMinutes.'|'.($sample ? '1' : '0');

        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        try {
            $result = match ($metric) {
                'api_5xx_rate' => $this->traffic($windowMinutes, 'rate5'),
                'api_4xx_rate' => $this->traffic($windowMinutes, 'rate4'),
                'api_p95_latency_ms' => $this->traffic($windowMinutes, 'p95'),
                'api_requests_per_minute' => $this->traffic($windowMinutes, 'rpm'),
                'db_connections_percent' => $this->fromOverview('connections_percent'),
                'db_cache_hit_percent' => $this->fromOverview('cache_hit_ratio', 100.0),
                'db_size_gb' => $this->fromOverview('size_bytes', 1 / 1073741824),
                'db_deadlocks' => $this->deadlocks($windowMinutes, $sample),
                'failed_jobs' => $this->failedJobs($windowMinutes),
                'pending_jobs_max' => $this->pendingJobs(),
                'replica_lag_seconds' => $this->replicaLag(),
                'backup_age_hours' => $this->backupAge(),
                'log_drain_failures' => $this->drainFailures(),
                'realtime_outbox_pending' => $this->outbox(),
                'sms_failure_rate' => $this->smsFailureRate($windowMinutes),
                'sms_gateway_offline_minutes' => $this->smsGatewayOffline(),
                'payment_failure_rate' => $this->paymentFailureRate($windowMinutes),
                default => $this->unknown(),
            };
        } catch (Throwable) {
            $result = $this->unknown();
        }

        return $this->memo[$key] = $result;
    }

    /**
     * @return array{status: string, value: float|null}
     */
    private function value(float $value): array
    {
        return ['status' => self::VALUE, 'value' => round($value, 4)];
    }

    /**
     * @return array{status: string, value: float|null}
     */
    private function unknown(): array
    {
        return ['status' => self::UNKNOWN, 'value' => null];
    }

    /**
     * @return array{status: string, value: float|null}
     */
    private function notApplicable(): array
    {
        return ['status' => self::NOT_APPLICABLE, 'value' => null];
    }

    /**
     * @return array{status: string, value: float|null}
     */
    private function traffic(int $minutes, string $what): array
    {
        if (! (bool) config('studio.reports.enabled', true)) {
            return $this->unknown();
        }

        $since = now()->utc()->subMinutes($minutes);
        $sums = implode(', ', array_map(static fn (string $column): string => "sum(b.{$column}) as {$column}", LatencyHistogram::columns()));
        $rows = app(DatabaseProbe::class)->rows(
            "select b.status_class, sum(b.count) as requests, {$sums} from studio_metric_buckets b where b.bucket_start >= ? group by b.status_class",
            [$since->format('Y-m-d H:i:sP')],
            (int) config('studio.reports.timeout_ms', 5000),
        );

        $classes = [];
        $bins = array_fill(0, LatencyHistogram::BINS, 0);
        foreach ($rows as $row) {
            $classes[(int) $row->status_class] = (int) $row->requests;
            foreach (LatencyHistogram::columns() as $bin => $column) {
                $bins[$bin] += (int) $row->{$column};
            }
        }
        $total = array_sum($classes);

        return match ($what) {
            'rate5' => $this->value($total > 0 ? ($classes[5] ?? 0) * 100 / $total : 0.0),
            'rate4' => $this->value($total > 0 ? ($classes[4] ?? 0) * 100 / $total : 0.0),
            'rpm' => $this->value($total / $minutes),
            default => ($p95 = LatencyHistogram::quantile($bins, 0.95)) === null ? $this->unknown() : $this->value($p95),
        };
    }

    /**
     * @return array{status: string, value: float|null}
     */
    private function fromOverview(string $key, float $factor = 1.0): array
    {
        $this->overview ??= $this->database->overview();

        if (! ($this->overview['available'] ?? false) || ! is_numeric($this->overview[$key] ?? null)) {
            return $this->unknown();
        }

        return $this->value((float) $this->overview[$key] * $factor);
    }

    /**
     * Deadlocks are a cumulative counter: the value is the growth seen over
     * the window, from samples kept in the cache by the evaluations (unknown
     * until two samples exist).
     *
     * @return array{status: string, value: float|null}
     */
    private function deadlocks(int $minutes, bool $sample): array
    {
        $this->overview ??= $this->database->overview();

        if (! ($this->overview['available'] ?? false) || ! is_numeric($this->overview['deadlocks'] ?? null)) {
            return $this->unknown();
        }

        $now = Carbon::now()->getTimestamp();
        $current = (int) $this->overview['deadlocks'];
        /** @var list<array{0: int, 1: int}> $samples */
        $samples = (array) Cache::get(self::SAMPLES_KEY.'deadlocks', []);
        $samples = array_values(array_filter($samples, static fn (array $s): bool => $s[0] >= $now - ($minutes + 2) * 60));

        $oldest = $samples[0] ?? null;

        if ($sample) {
            $samples[] = [$now, $current];
            Cache::put(self::SAMPLES_KEY.'deadlocks', $samples, 3600);
        }

        if ($oldest === null) {
            return $this->unknown();
        }

        return $this->value((float) ($current >= $oldest[1] ? $current - $oldest[1] : $current));
    }

    /**
     * @return array{status: string, value: float|null}
     */
    private function failedJobs(int $minutes): array
    {
        $report = $this->jobs->failed(now()->subMinutes($minutes));

        return ($report['available'] ?? false) ? $this->value((float) $report['total']) : $this->unknown();
    }

    /**
     * @return array{status: string, value: float|null}
     */
    private function pendingJobs(): array
    {
        $report = $this->jobs->pending();

        if (! ($report['available'] ?? false)) {
            return $this->unknown();
        }

        $pending = array_column((array) $report['queues'], 'pending');

        return $this->value($pending === [] ? 0.0 : (float) max($pending));
    }

    /**
     * @return array{status: string, value: float|null}
     */
    private function replicaLag(): array
    {
        $read = app(DatabaseStatusController::class)->readConnection();

        if (! ($read['configured'] ?? false)) {
            return $this->notApplicable();
        }

        if (! ($read['reachable'] ?? false) || ! is_numeric($read['replay_lag_seconds'] ?? null)) {
            return $this->unknown();
        }

        return $this->value((float) $read['replay_lag_seconds']);
    }

    /**
     * Hours since the newest backup: the pgBackRest report of the database
     * stack or the archives of the backup disk, whichever is newer.
     *
     * @return array{status: string, value: float|null}
     */
    private function backupAge(): array
    {
        $latest = null;

        try {
            $report = $this->backups->backups();
            $stopped = $report['items'][0]['stopped_at'] ?? null;
            if (($report['available'] ?? false) && is_string($stopped)) {
                $latest = Carbon::parse($stopped);
            }
        } catch (Throwable) {
        }

        try {
            $archive = app(ListBackupArchives::class)->handle()[0]['last_modified'] ?? null;
            if (is_int($archive) && ($latest === null || $archive > $latest->getTimestamp())) {
                $latest = Carbon::createFromTimestamp($archive);
            }
        } catch (Throwable) {
        }

        if ($latest === null) {
            return $this->unknown();
        }

        return $this->value(max(0.0, ($latest->diffInSeconds(now(), false)) / 3600));
    }

    /**
     * @return array{status: string, value: float|null}
     */
    private function drainFailures(): array
    {
        $failures = LogDrain::query()->where('enabled', true)->pluck('consecutive_failures');

        return $failures->isEmpty() ? $this->notApplicable() : $this->value((float) $failures->max());
    }

    /**
     * @return array{status: string, value: float|null}
     */
    private function outbox(): array
    {
        $report = $this->jobs->realtime();

        return ($report['available'] ?? false) && is_numeric($report['pending'] ?? null)
            ? $this->value((float) $report['pending'])
            : $this->unknown();
    }

    /**
     * Share of the messages that failed among those judged (sent, delivered,
     * failed) over the window, from the SMS log.
     *
     * @return array{status: string, value: float|null}
     */
    private function smsFailureRate(int $minutes): array
    {
        $counts = SmsMessage::query()->since(now()->subMinutes($minutes))
            ->where('status', '!=', SmsMessage::QUEUED)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $total = (int) $counts->sum();

        return $this->value($total > 0 ? (int) ($counts[SmsMessage::FAILED] ?? 0) * 100 / $total : 0.0);
    }

    /**
     * Minutes since the phone of the Android gateway was last seen (or the
     * gateway last worked); 0 while it is online; not applicable without a
     * configured gateway.
     *
     * @return array{status: string, value: float|null}
     */
    private function smsGatewayOffline(): array
    {
        if (! app(SmsProviders::class)->configured(SmsProviders::ANDROID_GATEWAY)) {
            return $this->notApplicable();
        }

        $minutes = app(SmsHealth::class)->gatewayOfflineMinutes();

        return $minutes === null ? $this->unknown() : $this->value($minutes);
    }

    /**
     * Share (percent) of the payments of the window that ended failed or
     * expired, among those that ended (succeeded, failed, cancelled, expired).
     * A payment the payer cancelled is not a failure of the platform.
     *
     * @return array{status: string, value: float|null}
     */
    private function paymentFailureRate(int $minutes): array
    {
        $counts = Payment::query()->where('created_at', '>=', now()->subMinutes($minutes))
            ->whereIn('status', [Payment::SUCCEEDED, Payment::FAILED, Payment::EXPIRED, Payment::REFUNDING, Payment::REFUNDED])
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $total = (int) $counts->sum();
        $failed = (int) ($counts[Payment::FAILED] ?? 0) + (int) ($counts[Payment::EXPIRED] ?? 0);

        return $this->value($total > 0 ? $failed * 100 / $total : 0.0);
    }
}
