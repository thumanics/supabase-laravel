<?php

namespace App\Models;

use App\Casts\PlainDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One measurement: an asset reported `value` for `metric` on `measured_on`.
 *
 * The table carries a UNIQUE (asset_id, metric, measured_on): a day is reported
 * once and only once, whatever the number of times the operator re-uploads the
 * same spreadsheet. `source` and `metric_import_id` keep the provenance, which
 * is what lets a fund tell a metered feed from a typed-in cell.
 */
class AssetMetric extends Model
{
    use HasFactory;

    protected $fillable = [
        'asset_id',
        'metric',
        'measured_on',
        'value',
        'unit',
        'source',
        'metric_import_id',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'asset_id' => 'integer',
            // A calendar day, written as `Y-m-d` on every engine. See the cast:
            // the built-in `date` cast writes `Y-m-d H:i:s`, which MySQL
            // truncates and SQLite keeps, and that difference silently broke
            // range queries and the unique key under the test driver.
            'measured_on' => PlainDate::class,
            'value' => 'decimal:4',
            'metric_import_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(MetricImport::class, 'metric_import_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForMetric(Builder $query, string $metric): Builder
    {
        return $query->where('metric', $metric);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeMeasuredBetween(Builder $query, string $from, string $to): Builder
    {
        return $query->whereBetween('measured_on', [$from, $to]);
    }

    /**
     * The declared metrics, read from config so adding one is never a migration.
     *
     * @return list<string>
     */
    public static function availableMetrics(): array
    {
        return array_keys((array) config('assets.metrics', []));
    }

    /**
     * @return array{unit?: string, aggregation?: string, min?: int|float, max?: int|float}|null
     */
    public static function definitionFor(string $metric): ?array
    {
        $definition = config('assets.metrics.'.$metric);

        return is_array($definition) ? $definition : null;
    }

    /**
     * `sum` for anything that accumulates (energy, money), `avg` for a rate.
     */
    public static function aggregationFor(string $metric): string
    {
        return (string) (self::definitionFor($metric)['aggregation'] ?? 'sum');
    }

    /**
     * The unit a metric is expressed in. The literal `currency` placeholder is
     * resolved against the asset, whose currency may differ per portfolio.
     */
    public static function unitFor(string $metric, ?Asset $asset = null): ?string
    {
        $unit = self::definitionFor($metric)['unit'] ?? null;

        if ($unit !== 'currency') {
            return $unit;
        }

        if ($asset === null) {
            return 'currency';
        }

        if (method_exists($asset, 'resolvedCurrency')) {
            return (string) $asset->resolvedCurrency();
        }

        return (string) ($asset->currency ?? 'currency');
    }

    /**
     * The latest day a measurement may be dated, as `Y-m-d`.
     *
     * Enforced by the manual-entry request AND by the CSV importer, from this
     * one place: a date a spreadsheet is refused for must be refused when it is
     * typed by hand too. See `assets.max_future_days` for why the bound exists.
     */
    public static function latestAcceptableDate(): string
    {
        $tolerance = max(0, (int) config('assets.max_future_days', 1));

        return CarbonImmutable::now()->startOfDay()->addDays($tolerance)->format('Y-m-d');
    }

    public function resolvedUnit(): ?string
    {
        return $this->unit ?: self::unitFor((string) $this->metric, $this->asset);
    }
}
