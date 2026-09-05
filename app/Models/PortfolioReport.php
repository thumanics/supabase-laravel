<?php

namespace App\Models;

use Database\Factories\PortfolioReportFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A quarterly (or monthly, yearly, custom) report handed to the fund's own
 * investors.
 *
 * `summary` is the whole point of the table: the figures are computed once and
 * frozen there, so re-reading a report a year later shows what was reported
 * that day and not what the database happens to say now. The PDF on the private
 * disk is only a rendering of that same snapshot.
 *
 * `file_path` is hidden: it is a private-disk path and callers reach the file
 * through GET /api/portfolio-reports/{report}/download, never directly.
 */
class PortfolioReport extends Model
{
    /** @use HasFactory<PortfolioReportFactory> */
    use HasFactory, SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /**
     * Everything the file layer writes (summary, file_path, file_size,
     * filename, error, timestamps) is deliberately NOT mass assignable: it is
     * stamped by GeneratePortfolioReportJob through the mark* methods below.
     *
     * @var list<string>
     */
    protected $fillable = [
        'portfolio_id',
        'title',
        'period',
        'period_start',
        'period_end',
        'status',
        'generated_by',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['file_path'];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'portfolio_id' => 'integer',
            'generated_by' => 'integer',
            'period_start' => 'date',
            'period_end' => 'date',
            'summary' => 'array',
            'file_size' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return list<string>
     */
    public static function statuses(): array
    {
        return (array) config('assets.reports.statuses', [
            self::STATUS_PENDING,
            self::STATUS_PROCESSING,
            self::STATUS_COMPLETED,
            self::STATUS_FAILED,
        ]);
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
    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_COMPLETED);
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_FAILED], true);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    /**
     * The disk the generated files live on. Always a private one: an investor
     * report is fund data and must never be reachable by guessing a URL.
     */
    public static function disk(): string
    {
        return (string) config('assets.reports.disk', 'local');
    }

    public function markProcessing(): void
    {
        $this->forceFill([
            'status' => self::STATUS_PROCESSING,
            'error' => null,
            'started_at' => now(),
            'finished_at' => null,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function markCompleted(array $summary, string $filePath, int $fileSize, string $filename): void
    {
        $this->forceFill([
            'status' => self::STATUS_COMPLETED,
            'summary' => $summary,
            'file_path' => $filePath,
            'file_size' => $fileSize,
            'filename' => $filename,
            'error' => null,
            'finished_at' => now(),
        ])->save();
    }

    public function markFailed(string $error): void
    {
        $this->forceFill([
            'status' => self::STATUS_FAILED,
            'file_path' => null,
            'file_size' => null,
            'filename' => null,
            'error' => $error,
            'finished_at' => now(),
        ])->save();
    }

    /**
     * Resets the row so the same period can be generated again in place. The
     * previous `summary` is cleared on purpose: a half-old snapshot next to a
     * new file would be worse than none.
     */
    public function resetForRegeneration(?int $generatedBy, string $title): void
    {
        $this->forceFill([
            'title' => $title,
            'status' => self::STATUS_PENDING,
            'summary' => null,
            'file_path' => null,
            'file_size' => null,
            'filename' => null,
            'error' => null,
            'generated_by' => $generatedBy,
            'started_at' => null,
            'finished_at' => null,
            'deleted_at' => null,
        ])->save();
    }
}
