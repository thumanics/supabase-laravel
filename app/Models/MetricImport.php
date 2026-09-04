<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The audit trail of an ingestion attempt.
 *
 * Every measurement that did not come from a hand-typed form points back at one
 * of these rows, so a fund can always answer "where did this number come from,
 * which file, uploaded by whom, and what did the importer reject that day".
 */
class MetricImport extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /**
     * @return list<string>
     */
    public static function statuses(): array
    {
        return [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_COMPLETED, self::STATUS_FAILED];
    }

    protected $fillable = [
        'asset_id',
        'filename',
        'stored_path',
        'source',
        'status',
        'rows_total',
        'rows_imported',
        'rows_updated',
        'rows_rejected',
        'errors',
        'started_at',
        'finished_at',
        'imported_by',
    ];

    protected $attributes = [
        'source' => 'csv_import',
        'status' => self::STATUS_PENDING,
        'rows_total' => 0,
        'rows_imported' => 0,
        'rows_updated' => 0,
        'rows_rejected' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'asset_id' => 'integer',
            'imported_by' => 'integer',
            'rows_total' => 'integer',
            'rows_imported' => 'integer',
            'rows_updated' => 'integer',
            'rows_rejected' => 'integer',
            'errors' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function metrics(): HasMany
    {
        return $this->hasMany(AssetMetric::class, 'metric_import_id');
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_FAILED], true);
    }

    public function markProcessing(): void
    {
        $this->forceFill([
            'status' => self::STATUS_PROCESSING,
            'started_at' => $this->started_at ?? now(),
        ])->save();
    }

    /**
     * @param  array{rows_total?: int, rows_imported?: int, rows_updated?: int, rows_rejected?: int}  $counters
     * @param  list<array{line: int, column: string|null, message: string}>  $errors
     */
    public function markCompleted(array $counters, array $errors = []): void
    {
        $this->forceFill(array_merge($counters, [
            'status' => self::STATUS_COMPLETED,
            'errors' => $errors === [] ? null : $errors,
            'finished_at' => now(),
        ]))->save();
    }

    /**
     * @param  array{rows_total?: int, rows_imported?: int, rows_updated?: int, rows_rejected?: int}  $counters
     * @param  list<array{line: int, column: string|null, message: string}>  $errors
     */
    public function markFailed(array $errors, array $counters = []): void
    {
        $this->forceFill(array_merge($counters, [
            'status' => self::STATUS_FAILED,
            'errors' => $errors === [] ? null : $errors,
            'finished_at' => now(),
        ]))->save();
    }
}
