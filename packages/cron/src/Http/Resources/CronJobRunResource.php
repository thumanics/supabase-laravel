<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use SupabaseLaravel\Cron\Models\CronJobRun;

/**
 * @mixin CronJobRun
 */
class CronJobRunResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cron_job_id' => $this->cron_job_id,
            'status' => $this->status,
            'trigger' => $this->trigger,
            'started_at' => $this->started_at->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'duration_ms' => $this->duration_ms,
            'exit_code' => $this->exit_code,
            'output' => $this->output,
            'error' => $this->error,
        ];
    }
}
