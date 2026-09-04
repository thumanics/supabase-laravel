<?php

namespace App\Http\Resources;

use App\Models\MetricImport;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The audit view of one ingestion attempt, and the payload the UI polls after
 * an upload: `status` drives the spinner, the four counters the summary, and
 * `errors` the "fix your file" table.
 *
 * `stored_path` is never exposed: it is a private-disk path and the file is
 * deleted as soon as the import completes.
 */
class MetricImportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray($request)
    {
        /** @var MetricImport $import */
        $import = $this->resource;

        $data = [
            'id' => $import->id,
            'asset_id' => $import->asset_id,
            'asset' => $this->whenLoaded('asset'),
            'filename' => $import->filename,
            'source' => $import->source,
            'status' => $import->status,
            'rows_total' => (int) $import->rows_total,
            'rows_imported' => (int) $import->rows_imported,
            'rows_updated' => (int) $import->rows_updated,
            'rows_rejected' => (int) $import->rows_rejected,
            'errors' => $import->errors ?? [],
            'started_at' => $import->started_at,
            'finished_at' => $import->finished_at,
            'imported_by' => $import->imported_by,
            'created_at' => $import->created_at,
            'updated_at' => $import->updated_at,
        ];

        if ($request->isMethod('get') && $request->route('metric_import')) {
            return [
                'message' => __('metric_imports.show'),
                'data' => $data,
            ];
        }

        if ($request->isMethod('delete')) {
            return [
                'message' => __('metric_imports.deleted'),
                'data' => $data,
            ];
        }

        return $data;
    }
}
