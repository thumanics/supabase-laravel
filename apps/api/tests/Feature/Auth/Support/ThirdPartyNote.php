<?php

declare(strict_types=1);

namespace Tests\Feature\Auth\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Fixture of the third-party authentication tests: a table whose rows are
 * only protected by row policies written against the claims of the caller.
 */
class ThirdPartyNote extends Model
{
    protected $table = 'tp_notes';

    protected $guarded = [];

    public $timestamps = false;
}
