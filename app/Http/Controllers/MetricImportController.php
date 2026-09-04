<?php

namespace App\Http\Controllers;

use App\Http\Requests\MetricImportRequest;
use App\Http\Resources\Collections\MetricImportCollection;
use App\Http\Resources\MetricImportResource;
use App\Jobs\ImportAssetMetricsJob;
use App\Models\MetricImport;
use App\Policies\MetricImportPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;

/**
 * The ingestion audit trail.
 *
 * Reads are open to any authenticated account so the UI can poll an upload it
 * started; `create` and `update` are refused by MetricImportPolicy, because the
 * single way a row appears here is the upload action below.
 */
class MetricImportController extends Controller
{
    protected $model = MetricImport::class;

    protected $policy = MetricImportPolicy::class;

    protected $resource = MetricImportResource::class;

    protected $collectionResource = MetricImportCollection::class;

    /**
     * Pinned to Orion's base request on purpose. Orion otherwise auto-discovers
     * App\Http\Requests\MetricImportRequest by naming convention, and that
     * class guards the UPLOAD endpoint (admin only, an asset in the route): it
     * would refuse every read of this resource.
     */
    protected $request = Request::class;

    public function limit(): int
    {
        return config('app.limit_pagination');
    }

    public function maxLimit(): int
    {
        return config('app.max_pagination');
    }

    public function searchableBy(): array
    {
        return ['filename', 'status', 'source'];
    }

    public function sortableBy(): array
    {
        return ['created_at', 'finished_at', 'status', 'rows_total'];
    }

    public function filterableBy(): array
    {
        return ['asset_id', 'status', 'source', 'imported_by', 'created_at'];
    }

    public function includes(): array
    {
        return ['asset'];
    }

    protected function buildFetchQuery(Request $request, array $requestedRelations): Builder
    {
        $query = parent::buildFetchQuery($request, $requestedRelations);

        if ($request->get('sort', []) === []) {
            $query->orderByDesc('id');
        }

        return $query;
    }

    /**
     * POST /api/assets/{asset}/metrics/import (multipart, field `file`)
     *
     * The file is stored on a PRIVATE disk, the audit row is created as
     * `pending`, and the parse is handed to a queued job so a 20 000-row
     * spreadsheet never holds the request open. Answers 202 with the row the UI
     * then polls on /api/metric-imports/{id}.
     */
    public function import(MetricImportRequest $request): JsonResponse
    {
        $asset = $request->targetAsset();
        $file = $request->file('file');

        $disk = $this->uploadDisk();
        $storedPath = Storage::disk($disk)->putFileAs(
            'metric-imports/'.$asset->id,
            $file,
            (string) Str::uuid().'.'.($file->getClientOriginalExtension() ?: 'csv')
        );

        if ($storedPath === false) {
            return response()->json(['message' => 'The measurement file could not be stored.'], 500);
        }

        $import = MetricImport::create([
            'asset_id' => $asset->id,
            'filename' => (string) $file->getClientOriginalName(),
            'stored_path' => $storedPath,
            'source' => (string) $request->input('source', 'csv_import'),
            'status' => MetricImport::STATUS_PENDING,
            'imported_by' => $request->user()?->id,
        ]);

        ImportAssetMetricsJob::dispatch(
            $import->id,
            $request->filled('metric') ? (string) $request->input('metric') : null,
            $request->filled('unit') ? (string) $request->input('unit') : null,
        );

        return response()->json([
            'message' => 'The measurement file was accepted and is being imported.',
            'data' => (new MetricImportResource($import->fresh()))->toArray($request),
        ], 202);
    }

    /**
     * The private system disk registered by AppServiceProvider (root
     * storage/app/private/temporaryDirectory, no public URL). Never the
     * `public` disk: an operator's file is fund data.
     */
    private function uploadDisk(): string
    {
        $disk = (string) config('uploads.disk', 'temporaryDirectory');

        return array_key_exists($disk, (array) config('filesystems.disks', []))
            ? $disk
            : (string) config('uploads.fallback_disk', 'local');
    }
}
