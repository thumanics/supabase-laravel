<?php

declare(strict_types=1);

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A monthly period of a fiscal year. Closed: its drafts are validated and no
 * entry can be dated in it any more.
 *
 * @property int $id
 * @property int $fiscal_year_id
 * @property int $number
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property ?Carbon $closed_at
 * @property ?int $closed_by
 */
class Period extends Model
{
    protected $table = 'accounting_periods';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'closed_at' => 'datetime', 'number' => 'integer'];
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }
}
