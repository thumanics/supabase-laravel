<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;

/**
 * A long running operation on a project (rerunnable state machine) (registry of the projects, connection `platform`).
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
