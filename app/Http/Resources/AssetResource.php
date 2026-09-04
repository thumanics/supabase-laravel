<?php

namespace App\Http\Resources;

use App\Models\Asset;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Administration view of a physical asset.
 *
 * `capacity_unit` and `currency` are the RESOLVED values: the asset's own when
 * it carries one, otherwise the default unit of its type (config/assets.php)
 * and the currency of its portfolio. The companion `*_inherited` booleans say
 * whether the value is stored on the row or inherited, so an edit form can send
 * `null` back instead of freezing the inherited value.
 */
class AssetResource extends JsonResource
{
    /**
     * The plain payload, without the message envelope.
     *
     * @return array<string, mixed>
     */
    public static function payload(Asset $asset): array
    {
        return [
            'id' => $asset->id,
            'portfolio_id' => $asset->portfolio_id,
            'name' => $asset->name,
            'slug' => $asset->slug,
            'reference' => $asset->reference,
            'type' => $asset->type,
            'status' => $asset->status,
            'operator' => $asset->operator,
            'country_id' => $asset->country_id,
            'site' => $asset->site,
            'latitude' => $asset->latitude,
            'longitude' => $asset->longitude,
            'capacity_value' => $asset->capacity_value,
            'capacity_unit' => $asset->resolvedCapacityUnit(),
            'capacity_unit_inherited' => blank($asset->capacity_unit),
            'commissioned_at' => $asset->commissioned_at?->toDateString(),
            'expected_annual_production' => $asset->expected_annual_production,
            'expected_annual_revenue' => $asset->expected_annual_revenue,
            'currency' => $asset->resolvedCurrency(),
            'currency_inherited' => blank($asset->currency),
            'notes' => $asset->notes,
            'created_by' => $asset->created_by,
            'created_at' => $asset->created_at,
            'updated_at' => $asset->updated_at,
            'deleted_at' => $asset->deleted_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray($request)
    {
        /** @var Asset $asset */
        $asset = $this->resource;

        $data = self::payload($asset) + [
            // Flat parent identity, always present: it comes from a sub-select,
            // so every row carries it whether or not the relation was requested.
            'portfolio_name' => $asset->getAttribute('portfolio_name'),
            'portfolio_slug' => $asset->getAttribute('portfolio_slug'),
            'portfolio' => $this->whenLoaded('portfolio'),
            'country' => $this->whenLoaded('country'),
            'creator' => $this->whenLoaded('creator'),
        ];

        if ($request->isMethod('get') && $request->route('asset')) {
            return [
                'message' => __('assets.show'),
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
                return __('assets.created');
            case 'PUT':
            case 'PATCH':
                return __('assets.updated');
            case 'DELETE':
                return __('assets.deleted');
            default:
                return __('assets.list');
        }
    }
}
