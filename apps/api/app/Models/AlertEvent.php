<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * History of Studio > Alerts: fired, resolved, and one `notified` or
 * `notify_failed` per channel tried. `detail` never holds a secret.
 *
 * @property int $id
 * @property ?int $rule_id
 * @property string $rule_name
 * @property string $type
 * @property string $severity
 * @property string $metric
 * @property ?float $value
 * @property ?float $threshold
 * @property ?int $channel_id
 * @property ?string $channel_name
 * @property ?string $detail
 * @property ?Carbon $created_at
 */
class AlertEvent extends Model
{
    public const TYPES = ['fired', 'resolved', 'notified', 'notify_failed'];

    public $timestamps = false;

    protected $table = 'alert_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'value' => 'float',
            'threshold' => 'float',
            'created_at' => 'datetime',
        ];
    }
}
