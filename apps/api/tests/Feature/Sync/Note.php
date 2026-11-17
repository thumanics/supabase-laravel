<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use Illuminate\Database\Eloquent\Model;

/**
 * Fixture of the sync tests: a table protected by an owner policy, with a
 * column the API never shows (`secret`, in $hidden).
 */
class Note extends Model
{
    public $timestamps = false;

    protected $table = 'offline_notes';

    protected $guarded = [];

    protected $hidden = ['secret'];
}
