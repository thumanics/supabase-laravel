<?php

namespace App\Jobs;

use App\Models\MetricImport;
use App\Services\Metrics\MetricImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Parses an uploaded measurement file out of the request cycle.
 *
 * Only the import id is carried, never the model: the row is rewritten by the
 * importer (status, counters, errors) and a serialized copy would be stale by
 * the time the worker picks it up. The upload defaults live here too, because
 * a file with no `metric` column takes the one supplied with the upload.
 */
class ImportAssetMetricsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * A parse is deterministic: retrying it would only re-fail, and would
     * re-run the upserts of the chunks that had already landed.
     */
    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly int $metricImportId,
        public readonly ?string $defaultMetric = null,
        public readonly ?string $defaultUnit = null,
    ) {
        $this->onQueue((string) config('assets.import.queue', 'default'));
    }

    public function handle(MetricImporter $importer): void
    {
        $import = MetricImport::find($this->metricImportId);

        if ($import === null || $import->isFinished()) {
            return;
        }

        $importer->run($import, $this->defaultMetric, $this->defaultUnit);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('ImportAssetMetricsJob failed for import '.$this->metricImportId.': '.($exception?->getMessage() ?? 'unknown'));

        $import = MetricImport::find($this->metricImportId);

        if ($import === null || $import->isFinished()) {
            return;
        }

        $import->markFailed([[
            'line' => 0,
            'column' => 'file',
            'message' => 'The import worker stopped: '.($exception?->getMessage() ?? 'unknown error'),
        ]]);
    }
}
