<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A long running operation on a project (rerunnable state machine) (registry of the projects, connection `platform`).
 *
 * @property int $id
 * @property int $project_id
 * @property string $type
 * @property string $status pending, running, done, failed
 * @property string|null $step last step done
 * @property string|null $error
 * @property string|null $requested_by
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
class ProjectOperation extends Model
{
    protected $connection = 'platform';

    protected $table = 'project_operations';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
