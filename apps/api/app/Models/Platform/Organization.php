<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;

/**
 * An organization that owns projects (registry of the projects, connection `platform`).
 */
class Organization extends Model
{
    protected $connection = 'platform';

    protected $table = 'organizations';

    protected $guarded = [];
}
