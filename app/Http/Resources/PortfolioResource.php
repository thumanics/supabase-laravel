<?php

namespace App\Http\Resources;

use App\Models\Portfolio;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Administration view of a portfolio.
 *
 * `assets_count` is only present when the query asked for it (the controller
 * adds a withCount on every fetch); it is never computed per row here.
 */
class PortfolioResource extends JsonResource
{
    /**
     * The plain payload, without the message envelope. Reused by
     * PortfolioController::overview, which embeds a portfolio inside its own
     * response shape.
     *
     * @return array<string, mixed>
     */
    public static function payload(Portfolio $portfolio): array
    {
        return [
            'id' => $portfolio->id,
            'name' => $portfolio->name,
            'slug' => $portfolio->slug,
            'description' => $portfolio->description,
            'manager' => $portfolio->manager,
            'currency' => $portfolio->currency,
            'is_active' => (bool) $portfolio->is_active,
            'assets_count' => $portfolio->assets_count !== null ? (int) $portfolio->assets_count : null,
            'created_by' => $portfolio->created_by,
            'created_at' => $portfolio->created_at,
            'updated_at' => $portfolio->updated_at,
            'deleted_at' => $portfolio->deleted_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray($request)
    {
        /** @var Portfolio $portfolio */
        $portfolio = $this->resource;

        $data = self::payload($portfolio) + [
            'assets' => $this->whenLoaded('assets'),
            'creator' => $this->whenLoaded('creator'),
        ];

        if ($request->isMethod('get') && $request->route('portfolio')) {
            return [
                'message' => __('portfolios.show'),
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
                return __('portfolios.created');
            case 'PUT':
            case 'PATCH':
                return __('portfolios.updated');
            case 'DELETE':
                return __('portfolios.deleted');
            default:
                return __('portfolios.list');
        }
    }
}
