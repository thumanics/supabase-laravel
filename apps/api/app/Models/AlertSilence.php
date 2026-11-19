<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Notifications of one rule (or of all of them: `rule_id` null) are
 * suppressed until `until`; the events are still recorded.
 *
 * @property int $id
 * @property ?int $rule_id
 * @property Carbon $until
 * @property string $reason
 * @property ?int $created_by
 */
class AlertSilence extends Model
{
    protected $table = 'alert_silences';

    protected $fillable = ['rule_id', 'until', 'reason', 'created_by'];

    protected function casts(): array
    {
        return ['until' => 'datetime'];
    }

    /**
     * @param  Builder<AlertSilence>  $query
     * @return Builder<AlertSilence>
     */
    public function scopeActive(Builder $query, ?Carbon $at = null): Builder
    {
        return $query->where('until', '>', $at ?? now());
    }

    public static function covers(AlertRule $rule, ?Carbon $at = null): bool
    {
        return self::query()->active($at)
            ->where(fn (Builder $q) => $q->whereNull('rule_id')->orWhere('rule_id', $rule->id))
            ->exists();
    }
}
