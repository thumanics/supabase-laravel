<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Fixture of the sync tests: the ONLY table with a UUID key (generated on the
 * device), soft-deleting, under an owner policy.
 */
class Item extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'offline_items';

    protected $guarded = [];
}
