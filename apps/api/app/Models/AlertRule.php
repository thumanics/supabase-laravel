<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A rule of Studio > Alerts: `metric` (catalogue of MetricCatalogue) judged
 * over the last `window_minutes` against `threshold`; it must hold for
 * `for_minutes` consecutive evaluations before it fires.
 *
 * @property int $id
 * @property string $name
 * @property bool $enabled
 * @property string $metric
 * @property string $comparator
 * @property float $threshold
 * @property int $window_minutes
 * @property int $for_minutes
 * @property string $severity
 * @property list<int> $channels
 * @property int $repeat_minutes
 * @property ?string $notes
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class AlertRule extends Model
{
    public const COMPARATORS = ['>', '>=', '<', '<='];

    public const SEVERITIES = ['info', 'warning', 'critical'];

    protected $table = 'alert_rules';

    protected $fillable = [
        'name', 'enabled', 'metric', 'comparator', 'threshold', 'window_minutes', 'for_minutes',
        'severity', 'channels', 'repeat_minutes', 'notes', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'threshold' => 'float',
            'window_minutes' => 'integer',
            'for_minutes' => 'integer',
            'repeat_minutes' => 'integer',
            'channels' => 'array',
        ];
    }

    /**
     * @return HasOne<AlertState, $this>
     */
    public function state(): HasOne
    {
        return $this->hasOne(AlertState::class, 'rule_id');
    }

    public function breached(float $value): bool
    {
        return match ($this->comparator) {
            '>' => $value > $this->threshold,
            '>=' => $value >= $this->threshold,
            '<' => $value < $this->threshold,
            default => $value <= $this->threshold,
        };
    }
}
