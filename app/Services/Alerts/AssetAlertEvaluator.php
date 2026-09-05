<?php

namespace App\Services\Alerts;

use App\Models\Asset;
use App\Models\AssetAlert;
use App\Models\AssetMetric;
use App\Models\User;
use App\Notifications\AssetAlertRaised;
use App\Services\Metrics\MetricSeriesBuilder;
use App\Services\OrionPolicyService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Turns measurements into the handful of facts a fund manager has to act on.
 *
 * Two questions are asked of every asset that is supposed to be reporting:
 *
 *  - is it still reporting at all (`missing_data`)? No news from an operator is
 *    not good news.
 *  - over the rolling window, did it deliver what was promised
 *    (`underperformance`)? The realised and expected figures come from
 *    MetricSeriesBuilder, which already prorates the annual target over the
 *    period — the maths is not restated here.
 *
 * ------------------------------------------------------------------------
 * The invariant: ONE live alert per (asset, type, metric)
 * ------------------------------------------------------------------------
 * An alert stream nobody trusts is worse than no alerts, so re-evaluating a
 * still-failing asset must never produce a second row. Every write therefore
 * goes through `liveAlert()`, which looks for an existing `open` or
 * `acknowledged` row for the couple and updates it; only when there is none is
 * a row inserted. The lookup and the write share one transaction, and the read
 * takes a row lock where the driver supports one, so two schedulers racing on
 * the same asset cannot both decide "there is nothing here yet".
 *
 * Consequences, and they are deliberate:
 *  - a still-failing asset gets its figures, `severity` and `last_evaluated_at`
 *    refreshed, not a duplicate;
 *  - an `acknowledged` alert stays acknowledged — somebody is on it — UNLESS
 *    the severity escalates, which reopens it and notifies again;
 *  - recovery resolves the live row, and the next failure legitimately opens a
 *    new one, which is why the history of `resolved` rows is kept.
 *
 * The class is pure in the sense that matters: it takes an asset and a
 * reference date and touches nothing else, so it is callable from a command, a
 * job or a test without a request.
 */
class AssetAlertEvaluator
{
    /**
     * The shape every entry point returns, so a caller can merge counters
     * without checking for missing keys.
     *
     * @var array<string, int>
     */
    public const EMPTY_SUMMARY = [
        'evaluated' => 0,
        'skipped' => 0,
        'raised' => 0,
        'updated' => 0,
        'escalated' => 0,
        'resolved' => 0,
    ];

    public function __construct(private readonly MetricSeriesBuilder $series) {}

    /**
     * @param  iterable<Asset>  $assets
     * @return array<string, int>
     */
    public function evaluateMany(iterable $assets, CarbonInterface|string|null $reference = null, bool $dryRun = false): array
    {
        $reference = $this->resolveReference($reference);
        $summary = self::EMPTY_SUMMARY;

        foreach ($assets as $asset) {
            foreach ($this->evaluate($asset, $reference, $dryRun) as $key => $count) {
                $summary[$key] += $count;
            }
        }

        return $summary;
    }

    /**
     * @return array<string, int>
     */
    public function evaluate(Asset $asset, CarbonInterface|string|null $reference = null, bool $dryRun = false): array
    {
        $reference = $this->resolveReference($reference);
        $summary = self::EMPTY_SUMMARY;

        // Only assets that are supposed to be measuring are judged: a planned
        // or decommissioned site reporting nothing is not a problem.
        if (! in_array((string) $asset->status, (array) config('assets.measuring_statuses', []), true)) {
            $summary['skipped']++;

            return $summary;
        }

        $summary['evaluated']++;

        $this->accumulate($summary, $this->evaluateMissingData($asset, $reference, $dryRun));

        foreach ((array) config('assets.alerts.metrics', []) as $metric) {
            $this->accumulate($summary, $this->evaluateUnderperformance($asset, (string) $metric, $reference, $dryRun));
        }

        return $summary;
    }

    // ---- The two questions --------------------------------------------------

    /**
     * A measuring asset silent for longer than `missing_data_days` raises an
     * alert; twice that long makes it critical.
     *
     * An asset that never reported is dated from its commissioning (or, failing
     * that, from its creation): a site commissioned yesterday has not gone
     * silent, it has simply not started.
     *
     * @return array<string, int>
     */
    private function evaluateMissingData(Asset $asset, CarbonImmutable $reference, bool $dryRun): array
    {
        $threshold = max(1, (int) config('assets.alerts.missing_data_days', 7));

        $lastMeasuredOn = $this->lastMeasuredOn($asset);
        $silentSince = $lastMeasuredOn ?? $this->assetStartedAt($asset);
        $daysSilent = (int) $silentSince->diffInDays($reference);

        $common = [
            'window_start' => $silentSince->format('Y-m-d'),
            'window_end' => $reference->format('Y-m-d'),
            'days_covered' => 0,
            'last_measured_on' => $lastMeasuredOn?->format('Y-m-d'),
            'achievement_rate' => null,
            'realised' => null,
            'expected' => null,
            'details' => [
                'days_silent' => $daysSilent,
                'threshold_days' => $threshold,
                'ever_reported' => $lastMeasuredOn !== null,
            ],
        ];

        if ($daysSilent <= $threshold) {
            return $this->resolveLive($asset, AssetAlert::TYPE_MISSING_DATA, null, $common, $dryRun);
        }

        $severity = $daysSilent >= $threshold * 2
            ? AssetAlert::SEVERITY_CRITICAL
            : AssetAlert::SEVERITY_WARNING;

        return $this->upsertLive($asset, AssetAlert::TYPE_MISSING_DATA, null, $severity, $common, $dryRun);
    }

    /**
     * Did the asset deliver what it promised over the rolling window?
     *
     * Skipped outright when the asset declares no annual target for the metric
     * (nothing to compare to) or when the window holds fewer than
     * `min_days_covered` reported days — too little data to accuse an operator
     * of underperforming, and an existing alert is left untouched rather than
     * being resolved on thin evidence.
     *
     * @return array<string, int>
     */
    private function evaluateUnderperformance(Asset $asset, string $metric, CarbonImmutable $reference, bool $dryRun): array
    {
        $annual = $asset->getAttribute($this->expectedColumn($metric));

        if ($annual === null || (float) $annual <= 0.0) {
            return self::EMPTY_SUMMARY;
        }

        $windowDays = max(1, (int) config('assets.alerts.window_days', 30));
        $start = $reference->subDays($windowDays - 1)->startOfDay();
        $end = $reference->startOfDay();

        $daysCovered = $this->daysCovered($asset, $metric, $start, $end);

        if ($daysCovered < (int) config('assets.alerts.min_days_covered', 7)) {
            return self::EMPTY_SUMMARY;
        }

        $totals = $this->series->build($asset, $metric, 'day', $start->format('Y-m-d'), $end->format('Y-m-d'))['totals'];
        $rate = $totals['achievement_rate'];

        if ($rate === null) {
            return self::EMPTY_SUMMARY;
        }

        $thresholds = $this->thresholds();

        $common = [
            'window_start' => $start->format('Y-m-d'),
            'window_end' => $end->format('Y-m-d'),
            'days_covered' => $daysCovered,
            'last_measured_on' => $this->lastMeasuredOn($asset, $metric)?->format('Y-m-d'),
            'achievement_rate' => $rate,
            'realised' => $totals['value'],
            'expected' => $totals['expected'],
            'details' => [
                'window_days' => $windowDays,
                'thresholds' => $thresholds,
                'unit' => AssetMetric::unitFor($metric, $asset),
                'aggregation' => AssetMetric::aggregationFor($metric),
            ],
        ];

        if ($rate >= $thresholds['warning']) {
            return $this->resolveLive($asset, AssetAlert::TYPE_UNDERPERFORMANCE, $metric, $common, $dryRun);
        }

        $severity = $rate < $thresholds['critical']
            ? AssetAlert::SEVERITY_CRITICAL
            : AssetAlert::SEVERITY_WARNING;

        return $this->upsertLive($asset, AssetAlert::TYPE_UNDERPERFORMANCE, $metric, $severity, $common, $dryRun);
    }

    // ---- Writing, and only ever one live row --------------------------------

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, int>
     */
    private function upsertLive(Asset $asset, string $type, ?string $metric, string $severity, array $attributes, bool $dryRun): array
    {
        $summary = self::EMPTY_SUMMARY;

        if ($dryRun) {
            $existing = $this->liveAlert($asset, $type, $metric);

            if ($existing === null) {
                $summary['raised']++;
            } elseif (AssetAlert::severityRank($severity) > AssetAlert::severityRank($existing->severity)) {
                $summary['escalated']++;
            } else {
                $summary['updated']++;
            }

            return $summary;
        }

        /** @var array{0: AssetAlert, 1: string} $outcome */
        $outcome = DB::transaction(function () use ($asset, $type, $metric, $severity, $attributes): array {
            $now = now();
            $alert = $this->liveAlert($asset, $type, $metric, lock: true);

            if ($alert === null) {
                $alert = new AssetAlert;
                $alert->fill($attributes);
                $alert->asset_id = $asset->id;
                $alert->portfolio_id = $asset->portfolio_id;
                $alert->type = $type;
                $alert->metric = $metric;
                $alert->severity = $severity;
                $alert->status = AssetAlert::STATUS_OPEN;
                $alert->raised_at = $now;
                $alert->last_evaluated_at = $now;
                $alert->save();

                return [$alert, 'raised'];
            }

            $escalated = AssetAlert::severityRank($severity) > AssetAlert::severityRank($alert->severity);

            $alert->fill($attributes);
            $alert->portfolio_id = $asset->portfolio_id;
            $alert->severity = $severity;
            $alert->last_evaluated_at = $now;

            // Somebody acknowledged the warning and the situation got worse:
            // the acknowledgement no longer covers what is happening, so the
            // alert goes back to `open` and is announced again.
            if ($escalated && $alert->status === AssetAlert::STATUS_ACKNOWLEDGED) {
                $alert->status = AssetAlert::STATUS_OPEN;
                $alert->acknowledged_at = null;
                $alert->acknowledged_by = null;
            }

            $alert->save();

            return [$alert, $escalated ? 'escalated' : 'updated'];
        });

        [$alert, $result] = $outcome;

        $summary[$result]++;

        // Notified outside the transaction: a broadcast or a mail must never be
        // able to roll back the evaluation, nor be emitted for a write that is
        // about to be rolled back.
        if ($result === 'raised' || $result === 'escalated') {
            $this->notifyAdministrators($alert, $result);
        }

        return $summary;
    }

    /**
     * The asset recovered: the live row is closed, keeping the figures that
     * justified the closure. Rows already `resolved` are left alone, which is
     * what makes a re-evaluation of a healthy asset a no-op.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, int>
     */
    private function resolveLive(Asset $asset, string $type, ?string $metric, array $attributes, bool $dryRun): array
    {
        $summary = self::EMPTY_SUMMARY;
        $alert = $this->liveAlert($asset, $type, $metric);

        if ($alert === null) {
            return $summary;
        }

        $summary['resolved']++;

        if ($dryRun) {
            return $summary;
        }

        $now = now();

        $alert->fill($attributes);
        $alert->status = AssetAlert::STATUS_RESOLVED;
        $alert->resolved_at = $now;
        $alert->last_evaluated_at = $now;
        $alert->save();

        return $summary;
    }

    /**
     * The single place the "one live alert per couple" invariant is expressed.
     *
     * `metric` is NULL for a `missing_data` alert, hence the explicit
     * `whereNull` branch: `where('metric', null)` would compare against NULL
     * and match nothing.
     */
    private function liveAlert(Asset $asset, string $type, ?string $metric, bool $lock = false): ?AssetAlert
    {
        $query = AssetAlert::query()
            ->where('asset_id', $asset->id)
            ->where('type', $type)
            ->live()
            ->when(
                $metric === null,
                fn ($builder) => $builder->whereNull('metric'),
                fn ($builder) => $builder->where('metric', $metric)
            )
            ->orderByDesc('id');

        if ($lock) {
            // No-op on SQLite, a real row lock on MySQL and PostgreSQL: two
            // schedulers racing on the same asset must not both conclude that
            // no live alert exists.
            $query->lockForUpdate();
        }

        return $query->first();
    }

    // ---- Helpers ------------------------------------------------------------

    /**
     * The most recent day the asset reported anything, all metrics confounded:
     * an operator sending availability but no production is not silent.
     */
    private function lastMeasuredOn(Asset $asset, ?string $metric = null): ?CarbonImmutable
    {
        $value = AssetMetric::query()
            ->where('asset_id', $asset->id)
            ->when($metric !== null, fn ($query) => $query->where('metric', $metric))
            ->max('measured_on');

        return $value === null ? null : CarbonImmutable::parse($value)->startOfDay();
    }

    /**
     * How many distinct days of the window actually carry a measurement. This
     * is what tells a genuine shortfall from a reporting gap.
     */
    private function daysCovered(Asset $asset, string $metric, CarbonImmutable $start, CarbonImmutable $end): int
    {
        return (int) AssetMetric::query()
            ->where('asset_id', $asset->id)
            ->forMetric($metric)
            ->whereBetween('measured_on', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->distinct()
            ->count('measured_on');
    }

    /**
     * When an asset that never reported started being expected to.
     */
    private function assetStartedAt(Asset $asset): CarbonImmutable
    {
        $reference = $asset->commissioned_at ?? $asset->created_at;

        return $reference === null
            ? CarbonImmutable::now()->startOfDay()
            : CarbonImmutable::parse($reference)->startOfDay();
    }

    /**
     * `expected_annual_production`, `expected_annual_revenue`... The convention
     * is the one MetricSeriesBuilder already relies on.
     */
    private function expectedColumn(string $metric): string
    {
        return 'expected_annual_'.$metric;
    }

    /**
     * @return array{warning: float, critical: float}
     */
    private function thresholds(): array
    {
        return [
            'warning' => (float) config('assets.alerts.thresholds.warning', 95),
            'critical' => (float) config('assets.alerts.thresholds.critical', 80),
        ];
    }

    private function resolveReference(CarbonInterface|string|null $reference): CarbonImmutable
    {
        if ($reference === null) {
            return CarbonImmutable::now()->startOfDay();
        }

        return CarbonImmutable::parse($reference)->startOfDay();
    }

    /**
     * @param  array<string, int>  $summary
     * @param  array<string, int>  $delta
     */
    private function accumulate(array &$summary, array $delta): void
    {
        foreach ($delta as $key => $count) {
            $summary[$key] += $count;
        }
    }

    /**
     * A new alert, or one that just got worse, is announced to the
     * administrators — the accounts the rest of the domain reserves its
     * mutations to.
     *
     * Deliberately swallowing every failure: a broken mail transport or an
     * unreachable broadcaster must never abort a nightly evaluation and leave
     * half the portfolio unjudged. The alert row is already committed; the
     * notification is a courtesy on top of it.
     */
    private function notifyAdministrators(AssetAlert $alert, string $reason): void
    {
        try {
            $administrators = User::role(OrionPolicyService::ADMIN_ROLE)->get();

            if ($administrators->isEmpty()) {
                return;
            }

            Notification::send($administrators, new AssetAlertRaised($alert, $reason));
        } catch (Throwable $exception) {
            Log::warning('Asset alert notification could not be sent.', [
                'alert_id' => $alert->id,
                'asset_id' => $alert->asset_id,
                'reason' => $reason,
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
