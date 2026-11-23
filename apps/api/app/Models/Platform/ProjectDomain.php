<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A host that selects a project (registry of the projects, connection `platform`).
 *
 * @property int $id
 * @property int $project_id
 * @property string $host
 * @property string $kind
 * @property bool $is_primary
 * @property Carbon|null $verified_at
 * @property Carbon|null $created_at
 */
class ProjectDomain extends Model
{
    protected $connection = 'platform';

    protected $table = 'project_domains';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'verified_at' => 'datetime'];
    }
}
