<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Imtigger\LaravelJobStatus\JobStatus as BaseJobStatus;

/**
 * History of every queued job (App\Listeners\RecordJobHistory) and live
 * progress of the Trackable ones (App\Traits\Trackable).
 *
 * @property string|null $uuid
 * @property string|null $connection
 * @property int|null $duration_ms
 * @property string|null $error
 * @property array<string, mixed>|null $payload
 * @property int|null $user_id
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class JobStatus extends BaseJobStatus
{
    protected $fillable = [
        'job_id',
        'uuid',
        'type',
        'queue',
        'connection',
        'attempts',
        'progress_now',
        'progress_max',
        'status',
        'input',
        'output',
        'error',
        'payload',
        'duration_ms',
        'started_at',
        'finished_at',
        'user_id',
        'description',
    ];

    protected $casts = [
        'input' => 'array',
        'output' => 'array',
        'payload' => 'array',
        'attempts' => 'integer',
        'duration_ms' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
