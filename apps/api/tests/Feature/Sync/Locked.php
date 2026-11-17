<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use Illuminate\Database\Eloquent\Model;

/**
 * Fixture of the sync tests: a table whose Orion policy refuses every listing.
 */
class Locked extends Model
{
    public $timestamps = false;

    protected $table = 'offline_locked';

    protected $guarded = [];
}
