<?php

namespace App\Models;

use Database\Factories\AssetAlertFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An asset drifted from what was promised, and somebody has to act.
 *
 * A row is written by AssetAlertEvaluator and by nothing else: the Orion
 * resource is read-only (AssetAlertPolicy refuses create/update/delete) and the
 * only mutations a human performs are `acknowledge` and `resolve`, which are
 * admin-only actions on AssetAlertController.
 *
 * The domain invariant is "at most one LIVE alert per (asset, type, metric)",
 * live meaning `open` or `acknowledged`. See the migration for why it is upheld
 * in the evaluator rather than by a unique index.
 */
class AssetAlert extends Model
{
    /** @use HasFactory<AssetAlertFactory> */
    use HasFactory;

    public const STATUS_OPEN = 'open';

    public const STATUS_ACKNOWLEDGED = 'acknowledged';

    public const STATUS_RESOLVED = 'resolved';

    public const TYPE_UNDERPERFORMANCE = 'underperformance';

    public const TYPE_MISSING_DATA = 'missing_data';

    public const SEVERITY_WARNING = 'warning';

    public const SEVERITY_CRITICAL = 'critical';

    /**
     * Statuses that mean "this alert is still a live problem".
     *
     * @var list<string>
     */
    public const LIVE_STATUSES = [self::STATUS_OPEN, self::STATUS_ACKNOWLEDGED];

    /**
     * Ordered from least to most severe, so an escalation is a plain integer
     * comparison rather than a chain of string tests.
     *
     * @var array<string, int>
     */
    public const SEVERITY_RANK = [
        self::SEVERITY_WARNING => 1,
        self::SEVERITY_CRITICAL => 2,
    ];

    /**
     * Everything here is written by the evaluator. `acknowledged_by`,
     * `acknowledged_at` and `resolved_at` are deliberately absent: they are
     * stamped by AssetAlertController from the authenticated user, never taken
     * from a payload.
     *
     * @var list<string>
     */
    protected $fillable = [
        'asset_id',
        'portfolio_id',
        'type',
        'metric',
        'severity',
        'status',
        'achievement_rate',
        'realised',
        'expected',
        'window_start',
        'window_end',
        'days_covered',
        'last_measured_on',
        'details',
        'raised_at',
        'last_evaluated_at',
    ];

    protected $attributes = [
        'status' => self::STATUS_OPEN,
        'days_covered' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'asset_id' => 'integer',
            'portfolio_id' => 'integer',
            'achievement_rate' => 'decimal:2',
            'realised' => 'decimal:4',
            'expected' => 'decimal:4',
            'window_start' => 'date',
            'window_end' => 'date',
            'days_covered' => 'integer',
            'last_measured_on' => 'date',
            'details' => 'array',
            'raised_at' => 'datetime',
            'last_evaluated_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
            'acknowledged_by' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * @return BelongsTo<Portfolio, $this>
     */
    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    /**
     * Alerts that still describe a live problem: open, or acknowledged by
     * somebody who has not fixed it yet.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereIn('status', self::LIVE_STATUSES);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForPortfolio(Builder $query, int|string $portfolioId): Builder
    {
        return $query->where('portfolio_id', $portfolioId);
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE_STATUSES, true);
    }

    public function isResolved(): bool
    {
        return $this->status === self::STATUS_RESOLVED;
    }

    public static function severityRank(?string $severity): int
    {
        return self::SEVERITY_RANK[$severity] ?? 0;
    }

    /**
     * The declared alert types, read from config so adding one is never a
     * migration.
     *
     * @return list<string>
     */
    public static function availableTypes(): array
    {
        return array_values((array) config('assets.alerts.types', []));
    }

    /**
     * @return list<string>
     */
    public static function availableSeverities(): array
    {
        return array_values((array) config('assets.alerts.severities', []));
    }

    /**
     * @return list<string>
     */
    public static function availableStatuses(): array
    {
        return array_values((array) config('assets.alerts.statuses', []));
    }
}
