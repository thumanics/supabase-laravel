<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;

/**
 * A secret of a project, encrypted with the application key (registry of the projects, connection `platform`).
 *
 * @property int $id
 * @property int $project_id
 * @property string $key
 * @property string $ciphertext
 */
class ProjectSecret extends Model
{
    protected $connection = 'platform';

    protected $table = 'project_secrets';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['ciphertext' => 'encrypted'];
    }
}
