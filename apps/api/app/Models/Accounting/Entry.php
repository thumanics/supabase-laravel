<?php

declare(strict_types=1);

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * The header of an accounting entry (écriture). A draft can be changed or
 * deleted; a validated entry has a piece number and is immutable (database
 * trigger): it is corrected by a reversing entry.
 *
 * @property int $id
 * @property int $journal_id
 * @property int $fiscal_year_id
 * @property ?int $number
 * @property Carbon $entry_date
 * @property string $label
 * @property ?string $piece_ref
 * @property string $currency
 * @property string $status
 * @property ?string $source_type
 * @property ?string $source_id
 * @property ?string $source_kind
 * @property ?int $reverses_entry_id
 * @property ?int $created_by
 * @property ?int $validated_by
 * @property ?Carbon $validated_at
 */
class Entry extends Model
{
    public const DRAFT = 'draft';

    public const VALIDATED = 'validated';

    protected $table = 'accounting_entries';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['entry_date' => 'date', 'validated_at' => 'datetime', 'number' => 'integer'];
    }

    /**
     * @return BelongsTo<Journal, $this>
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class);
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /**
     * @return HasMany<EntryLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(EntryLine::class)->orderBy('line_no');
    }

    /**
     * @return HasOne<Entry, $this>
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_entry_id');
    }

    public function isValidated(): bool
    {
        return $this->status === self::VALIDATED;
    }

    /**
     * "VT-2026-000012" for a validated entry, null for a draft. Load
     * `journal` and `fiscalYear` first.
     */
    public function reference(): ?string
    {
        if ($this->number === null) {
            return null;
        }

        return sprintf('%s-%d-%06d', $this->journal->code, $this->fiscalYear->year, $this->number);
    }
}
