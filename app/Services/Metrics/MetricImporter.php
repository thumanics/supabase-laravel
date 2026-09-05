<?php

namespace App\Services\Metrics;

use App\Models\Asset;
use App\Models\AssetMetric;
use App\Models\MetricImport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The heart of lot 2: turns an uploaded file into rows of `asset_metrics`,
 * without ever duplicating a day.
 *
 * Idempotence is not a convention here, it is a database constraint: rows are
 * UPSERTed on the UNIQUE (asset_id, metric, measured_on), so re-uploading the
 * same file a second time updates the same rows and reports them as updated
 * rather than imported. Everything the importer refuses is kept as
 * `{line, column, message}` on the import row, capped at
 * config('assets.import.max_reported_errors'), so the operator can fix the file
 * instead of guessing.
 */
class MetricImporter
{
    private const CHUNK = 500;

    /**
     * @var array{rows_total: int, rows_imported: int, rows_updated: int, rows_rejected: int}
     */
    private array $counters = [
        'rows_total' => 0,
        'rows_imported' => 0,
        'rows_updated' => 0,
        'rows_rejected' => 0,
    ];

    /**
     * @var list<array{line: int, column: string|null, message: string}>
     */
    private array $errors = [];

    /**
     * Assets already resolved from a `reference` cell, so a 20 000-row file
     * costs one query per distinct reference rather than one per row.
     *
     * @var array<string, Asset|null>
     */
    private array $referenceCache = [];

    public function run(MetricImport $import, ?string $defaultMetric = null, ?string $defaultUnit = null): void
    {
        $this->reset();

        $import->markProcessing();

        $disk = Storage::disk($this->diskName());
        $storedPath = (string) $import->stored_path;

        if ($storedPath === '' || ! $disk->exists($storedPath)) {
            $this->error(0, 'file', 'The uploaded file is no longer available on the server.');
            $import->markFailed($this->errors);

            return;
        }

        $reader = new MetricCsvReader($disk->path($storedPath));

        try {
            $reader->open();

            $maxRows = (int) config('assets.import.max_rows', 20000);
            $total = $reader->countDataRows();

            if ($total > $maxRows) {
                $this->error(0, 'file', "The file carries {$total} rows, which is over the {$maxRows} allowed per import.");
                $import->markFailed($this->errors, ['rows_total' => $total]);

                return;
            }

            $this->consume($reader, $import, $defaultMetric, $defaultUnit);
        } catch (UnreadableMetricFileException $exception) {
            $this->error(0, 'file', $exception->getMessage());
            $import->markFailed($this->errors, $this->counters);

            return;
        } catch (Throwable $exception) {
            $this->error(0, 'file', 'The import stopped on an unexpected error: '.$exception->getMessage());
            $import->markFailed($this->errors, $this->counters);

            return;
        }

        $import->markCompleted($this->counters, $this->errors);

        // The file has done its job; only a failed import keeps it so the
        // operator can download what they sent and fix it.
        $disk->delete($storedPath);
        $import->forceFill(['stored_path' => null])->save();
    }

    private function consume(MetricCsvReader $reader, MetricImport $import, ?string $defaultMetric, ?string $defaultUnit): void
    {
        $metrics = (array) config('assets.metrics', []);
        $buffer = [];

        foreach ($reader->rows() as [$line, $row]) {
            $this->counters['rows_total']++;

            $point = $this->buildPoint($line, $row, $import, $metrics, $defaultMetric, $defaultUnit);

            if ($point === null) {
                continue;
            }

            // Keying the buffer collapses a day repeated inside the same file:
            // an UPSERT statement cannot touch the same conflict target twice.
            $buffer[$point['asset_id'].'|'.$point['metric'].'|'.$point['measured_on']] = $point;

            if (count($buffer) >= self::CHUNK) {
                $this->flush($buffer);
                $buffer = [];
            }
        }

        $this->flush($buffer);
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, array<string, mixed>>  $metrics
     * @return array<string, mixed>|null
     */
    private function buildPoint(
        int $line,
        array $row,
        MetricImport $import,
        array $metrics,
        ?string $defaultMetric,
        ?string $defaultUnit
    ): ?array {
        $metric = $row['metric'] ?? '';
        $metric = $metric !== '' ? $metric : (string) $defaultMetric;

        if ($metric === '') {
            $this->reject($line, 'metric', 'No metric on the line and none supplied with the upload.');

            return null;
        }

        if (! array_key_exists($metric, $metrics)) {
            $this->reject($line, 'metric', "Unknown metric [{$metric}].");

            return null;
        }

        $measuredOn = MetricValueParser::date($row['measured_on'] ?? null);

        if ($measuredOn === null) {
            $raw = trim((string) ($row['measured_on'] ?? ''));
            $formats = implode(', ', (array) config('assets.import.date_formats', []));
            $this->reject($line, 'measured_on', "Unparsable date [{$raw}]; expected one of: {$formats}.");

            return null;
        }

        // A measurement records something that already happened. A mistyped year
        // is the common case, and an undetected one silences that asset's
        // `missing_data` alert for as long as the wrong date stays in the future.
        $latest = AssetMetric::latestAcceptableDate();

        if ($measuredOn > $latest) {
            $this->reject($line, 'measured_on', "Date [{$measuredOn}] is in the future (latest accepted: {$latest}); check the year.");

            return null;
        }

        $value = MetricValueParser::number($row['value'] ?? null);

        if ($value === null) {
            $raw = trim((string) ($row['value'] ?? ''));
            $this->reject($line, 'value', "Value [{$raw}] is not a number.");

            return null;
        }

        $definition = $metrics[$metric];

        if (isset($definition['min']) && $value < (float) $definition['min']) {
            $this->reject($line, 'value', "Value {$value} is below the minimum of {$definition['min']} for [{$metric}].");

            return null;
        }

        if (isset($definition['max']) && $value > (float) $definition['max']) {
            $this->reject($line, 'value', "Value {$value} is above the maximum of {$definition['max']} for [{$metric}].");

            return null;
        }

        $asset = $this->resolveAsset($line, $row, $import);

        if ($asset === null) {
            return null;
        }

        $unit = $row['unit'] ?? '';
        $unit = $unit !== '' ? $unit : ($defaultUnit ?: AssetMetric::unitFor($metric, $asset));

        return [
            'asset_id' => $asset->id,
            'metric' => $metric,
            'measured_on' => $measuredOn,
            'value' => $value,
            'unit' => $unit,
            'source' => $import->source,
            'metric_import_id' => $import->id,
            'created_by' => $import->imported_by,
        ];
    }

    /**
     * A row may name another asset of the SAME portfolio through its
     * `reference`. Crossing a portfolio boundary is refused: an operator with
     * an upload right on one fund's asset must never be able to write a
     * measurement into another fund's books by typing its reference.
     *
     * @param  array<string, string>  $row
     */
    private function resolveAsset(int $line, array $row, MetricImport $import): ?Asset
    {
        $reference = trim((string) ($row['reference'] ?? ''));

        if ($reference === '') {
            if ($import->asset === null) {
                $this->reject($line, 'reference', 'No reference on the line and the import targets no asset.');

                return null;
            }

            return $import->asset;
        }

        if (! array_key_exists($reference, $this->referenceCache)) {
            $this->referenceCache[$reference] = Asset::query()->where('reference', $reference)->first();
        }

        $asset = $this->referenceCache[$reference];

        if ($asset === null) {
            $this->reject($line, 'reference', "Unknown asset reference [{$reference}].");

            return null;
        }

        $target = $import->asset;

        if ($target !== null && (int) $asset->portfolio_id !== (int) $target->portfolio_id) {
            $this->reject($line, 'reference', "Asset [{$reference}] belongs to another portfolio and was refused.");

            return null;
        }

        return $asset;
    }

    /**
     * @param  array<string, array<string, mixed>>  $buffer
     */
    private function flush(array $buffer): void
    {
        if ($buffer === []) {
            return;
        }

        $rows = array_values($buffer);

        DB::transaction(function () use ($buffer, $rows): void {
            $existing = $this->existingKeys($rows);
            $updated = count(array_intersect_key($buffer, $existing));

            AssetMetric::query()->upsert(
                $rows,
                ['asset_id', 'metric', 'measured_on'],
                ['value', 'unit', 'source', 'metric_import_id']
            );

            $this->counters['rows_updated'] += $updated;
            $this->counters['rows_imported'] += count($rows) - $updated;
        });
    }

    /**
     * The `asset_id|metric|measured_on` keys of the chunk that are already in
     * the table. The three whereIn clauses over-select on purpose (they are a
     * cross product); the intersection with the chunk's own keys is what makes
     * the inserted/updated split exact.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, true>
     */
    private function existingKeys(array $rows): array
    {
        $assetIds = array_values(array_unique(array_column($rows, 'asset_id')));
        $metrics = array_values(array_unique(array_column($rows, 'metric')));
        $dates = array_values(array_unique(array_column($rows, 'measured_on')));

        $keys = [];

        AssetMetric::query()
            ->whereIn('asset_id', $assetIds)
            ->whereIn('metric', $metrics)
            ->whereIn('measured_on', $dates)
            ->select(['asset_id', 'metric', 'measured_on'])
            ->cursor()
            ->each(function (AssetMetric $metric) use (&$keys): void {
                $keys[$metric->asset_id.'|'.$metric->metric.'|'.$metric->measured_on->format('Y-m-d')] = true;
            });

        return $keys;
    }

    private function reject(int $line, ?string $column, string $message): void
    {
        $this->counters['rows_rejected']++;
        $this->error($line, $column, $message);
    }

    /**
     * @return array{line: int, column: string|null, message: string}
     */
    private function error(int $line, ?string $column, string $message): array
    {
        $entry = ['line' => $line, 'column' => $column, 'message' => $message];

        if (count($this->errors) < (int) config('assets.import.max_reported_errors', 200)) {
            $this->errors[] = $entry;
        }

        return $entry;
    }

    private function diskName(): string
    {
        $disk = (string) config('uploads.disk', 'temporaryDirectory');

        return array_key_exists($disk, (array) config('filesystems.disks', []))
            ? $disk
            : (string) config('uploads.fallback_disk', 'local');
    }

    private function reset(): void
    {
        $this->counters = [
            'rows_total' => 0,
            'rows_imported' => 0,
            'rows_updated' => 0,
            'rows_rejected' => 0,
        ];
        $this->errors = [];
        $this->referenceCache = [];
    }
}
