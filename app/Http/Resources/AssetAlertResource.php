<?php

namespace App\Http\Resources;

use App\Models\AssetAlert;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The alert as the dashboards read it.
 *
 * The decimal columns are cast back to floats on the way out: Eloquent hands a
 * `decimal(20,4)` over as a string, and every gauge in the Angular app would
 * otherwise have to re-parse it. `asset_name` and `portfolio_name` are flat
 * scalars added by the controller's sub-selects, so every row carries the
 * identity of what it is about whether or not the relations were included.
 */
class AssetAlertResource extends JsonResource
{
    /**
     * The plain payload, without the message envelope. Reused by the
     * acknowledge / resolve actions, which embed one alert in their own
     * response shape.
     *
     * @return array<string, mixed>
     */
    public static function payload(AssetAlert $alert): array
    {
        return [
            'id' => $alert->id,
            'asset_id' => $alert->asset_id,
            'portfolio_id' => $alert->portfolio_id,
            'type' => $alert->type,
            'metric' => $alert->metric,
            'severity' => $alert->severity,
            'status' => $alert->status,
            'achievement_rate' => $alert->achievement_rate === null ? null : (float) $alert->achievement_rate,
            'realised' => $alert->realised === null ? null : (float) $alert->realised,
            'expected' => $alert->expected === null ? null : (float) $alert->expected,
            'window_start' => $alert->window_start?->format('Y-m-d'),
            'window_end' => $alert->window_end?->format('Y-m-d'),
            'days_covered' => (int) $alert->days_covered,
            'last_measured_on' => $alert->last_measured_on?->format('Y-m-d'),
            'details' => $alert->details ?? [],
            'raised_at' => $alert->raised_at,
            'last_evaluated_at' => $alert->last_evaluated_at,
            'acknowledged_at' => $alert->acknowledged_at,
            'acknowledged_by' => $alert->acknowledged_by,
            'resolved_at' => $alert->resolved_at,
            'created_at' => $alert->created_at,
            'updated_at' => $alert->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray($request)
    {
        /** @var AssetAlert $alert */
        $alert = $this->resource;

        $data = self::payload($alert) + [
            'asset_name' => $alert->getAttribute('asset_name'),
            'asset_slug' => $alert->getAttribute('asset_slug'),
            'portfolio_name' => $alert->getAttribute('portfolio_name'),
            'portfolio_slug' => $alert->getAttribute('portfolio_slug'),
            'asset' => $this->whenLoaded('asset'),
            'portfolio' => $this->whenLoaded('portfolio'),
            'acknowledger' => $this->whenLoaded('acknowledger'),
        ];

        if ($request->isMethod('get') && $request->route('asset_alert')) {
            return [
                'message' => __('asset_alerts.show'),
                'data' => $data,
            ];
        }

        return $data;
    }
}
