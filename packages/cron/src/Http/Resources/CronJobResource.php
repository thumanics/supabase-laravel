<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use SupabaseLaravel\Cron\Models\CronJob;

/**
 * @mixin CronJob
 */
class CronJobResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'schedule' => $this->schedule,
            'timezone' => $this->timezone,
            'type' => $this->type,
            'target' => $this->target,
            'arguments' => $this->argumentList(),
            'active' => $this->active,
            'last_run_at' => $this->last_run_at?->toIso8601String(),
            'last_status' => $this->last_status,
            'last_output' => $this->last_output,
            'next_run_at' => $this->next_run_at?->toIso8601String(),
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
