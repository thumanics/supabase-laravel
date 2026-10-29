<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\JobStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the job history (job_statuses) for the administration.
 *
 * @mixin JobStatus
 */
class JobStatusResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'job_id' => $this->job_id,
            'type' => $this->type,
            'queue' => $this->queue,
            'connection' => $this->connection,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'progress_now' => $this->progress_now,
            'progress_max' => $this->progress_max,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'duration_ms' => $this->duration_ms,
            'error' => $this->error,
            'payload' => $this->payload,
            'output' => $this->output,
            'user' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
