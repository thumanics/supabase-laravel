<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Where a rule stands: `state` ok / pending / firing, `reading` value /
 * unknown (metric not computable) / na (not applicable, e.g. no replica),
 * the consecutive breaching and clear evaluations, the last value.
 *
 * @property int $rule_id
 * @property string $state
 * @property string $reading
 * @property ?Carbon $since
 * @property int $breach_count
 * @property int $clear_count
 * @property ?float $last_value
 * @property ?Carbon $last_evaluated_at
 * @property ?Carbon $last_notified_at
 * @property ?Carbon $last_attempt_at
 */
class AlertState extends Model
{
    public const OK = 'ok';

    public const PENDING = 'pending';

    public const FIRING = 'firing';

    protected $table = 'alert_states';

    protected $primaryKey = 'rule_id';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'since' => 'datetime',
            'breach_count' => 'integer',
            'clear_count' => 'integer',
            'last_value' => 'float',
            'last_evaluated_at' => 'datetime',
            'last_notified_at' => 'datetime',
            'last_attempt_at' => 'datetime',
        ];
    }

    public static function forRule(AlertRule $rule): self
    {
        return self::query()->firstOrCreate(['rule_id' => $rule->id], [
            'state' => self::OK,
            'reading' => 'value',
            'breach_count' => 0,
            'clear_count' => 0,
        ]);
    }
}
