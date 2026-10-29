<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One execution of a scheduled job (pg_cron `cron.job_run_details`).
 *
 * @property int $id
 * @property int $cron_job_id
 * @property string $status
 * @property string $trigger
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property int|null $duration_ms
 * @property int|null $exit_code
 * @property string|null $output
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CronJobRun extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [self::STATUS_RUNNING, self::STATUS_SUCCEEDED, self::STATUS_FAILED];

    public const TRIGGER_SCHEDULE = 'schedule';

    public const TRIGGER_MANUAL = 'manual';

    protected $table = 'cron_job_runs';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'cron_job_id',
        'status',
        'trigger',
        'started_at',
        'finished_at',
        'duration_ms',
        'exit_code',
        'output',
        'error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'duration_ms' => 'integer',
            'exit_code' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<CronJob, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(CronJob::class, 'cron_job_id');
    }
}
