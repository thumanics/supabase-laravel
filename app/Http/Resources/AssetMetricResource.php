<?php

namespace App\Http\Resources;

use App\Models\AssetMetric;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A single measurement.
 *
 * `value` is cast back to a float on the way out: the column is decimal(20,4)
 * and Eloquent hands it over as a string, which every charting library in the
 * Angular app would then have to re-parse.
 */
class AssetMetricResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray($request)
    {
        /** @var AssetMetric $metric */
        $metric = $this->resource;

        $data = [
            'id' => $metric->id,
            'asset_id' => $metric->asset_id,
            'asset' => $this->whenLoaded('asset'),
            'metric' => $metric->metric,
            'measured_on' => $metric->measured_on?->format('Y-m-d'),
            'value' => (float) $metric->value,
            'unit' => $metric->unit,
            'source' => $metric->source,
            'metric_import_id' => $metric->metric_import_id,
            'created_by' => $metric->created_by,
            'created_at' => $metric->created_at,
            'updated_at' => $metric->updated_at,
        ];

        if ($request->isMethod('get') && $request->route('asset_metric')) {
            return [
                'message' => __('asset_metrics.show'),
                'data' => $data,
            ];
        }

        if ($request->isMethod('post') || $request->isMethod('put') || $request->isMethod('patch') || $request->isMethod('delete')) {
            if (strpos($request->getPathInfo(), 'search') === false) {
                return [
                    'message' => $this->successMessage($request),
                    'data' => $data,
                ];
            }
        }

        return $data;
    }

    private function successMessage($request): string
    {
        switch ($request->method()) {
            case 'POST':
                return __('asset_metrics.created');
            case 'PUT':
            case 'PATCH':
                return __('asset_metrics.updated');
            case 'DELETE':
                return __('asset_metrics.deleted');
            default:
                return __('asset_metrics.list');
        }
    }
}
