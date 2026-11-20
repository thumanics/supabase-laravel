<?php

declare(strict_types=1);

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $entry_id
 * @property int $line_no
 * @property int $account_id
 * @property ?string $label
 * @property int $debit
 * @property int $credit
 * @property string $currency
 * @property ?string $third_party
 */
class EntryLine extends Model
{
    public $timestamps = false;

    protected $table = 'accounting_entry_lines';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['debit' => 'integer', 'credit' => 'integer', 'line_no' => 'integer'];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Entry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }
}
