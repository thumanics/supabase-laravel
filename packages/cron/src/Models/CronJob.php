<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A scheduled job (pg_cron `cron.job`). Written by the administration API
 * only, read by the scheduler on every tick.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property string $schedule
 * @property string|null $timezone
 * @property string $type
 * @property string $target
 * @property array<string, mixed>|null $arguments
 * @property bool $active
 * @property Carbon|null $last_run_at
 * @property string|null $last_status
 * @property string|null $last_output
 * @property Carbon|null $next_run_at
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CronJob extends Model
{
    public const TYPE_COMMAND = 'command';

    public const TYPE_JOB = 'job';

    public const TYPES = [self::TYPE_COMMAND, self::TYPE_JOB];

    protected $table = 'cron_jobs';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
        'schedule',
        'timezone',
        'type',
        'target',
        'arguments',
        'active',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'active' => 'boolean',
            'last_run_at' => 'datetime',
            'next_run_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<CronJobRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(CronJobRun::class, 'cron_job_id');
    }

    /**
     * Named arguments handed to the command or the job constructor.
     *
     * @return array<string, mixed>
     */
    public function argumentList(): array
    {
        return is_array($this->arguments) ? $this->arguments : [];
    }
}
