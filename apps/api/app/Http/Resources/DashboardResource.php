<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/admin/dashboard, wrapped in `data`. The resource is the array
 * App\Actions\Dashboard\BuildDashboard returns.
 */
class DashboardResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $dashboard */
        $dashboard = $this->resource;

        return [
            'days' => $dashboard['days'],
            'stats' => $dashboard['stats'],
            'logins' => $dashboard['logins'],
            'services' => $dashboard['services'],
            'recent_activity' => $dashboard['recent_activity'],
        ];
    }
}
