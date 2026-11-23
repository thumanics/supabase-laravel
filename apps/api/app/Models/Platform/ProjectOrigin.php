<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;

/**
 * A CORS origin (kind cors) or a Sanctum stateful domain (kind stateful) of a project (registry of the projects, connection `platform`).
 */
class ProjectOrigin extends Model
{
    protected $connection = 'platform';

    protected $table = 'project_origins';

    protected $guarded = [];
}
