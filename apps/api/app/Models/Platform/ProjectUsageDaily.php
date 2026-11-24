<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a project used on one day (registry, connection `platform`).
 *
 * @property int $id
 * @property int $project_id
 * @property Carbon $day
 * @property int $db_bytes
 * @property int $storage_bytes
 * @property int $api_requests
 * @property int $realtime_messages
 * @property int $active_users
 * @property int $users
 * @property list<string>|null $over_limits
 */
class ProjectUsageDaily extends Model
{
    protected $connection = 'platform';

    protected $table = 'project_usage_daily';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'day' => 'date',
            'db_bytes' => 'integer',
            'storage_bytes' => 'integer',
            'api_requests' => 'integer',
            'realtime_messages' => 'integer',
            'active_users' => 'integer',
            'users' => 'integer',
            'over_limits' => 'array',
        ];
    }
}
