<?php

namespace Tests\Feature\Rls\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Throw-away model backed by the `rls_notes` table the RLS tests create.
 */
class RlsNote extends Model
{
    protected $table = 'rls_notes';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['is_public' => 'boolean'];
}
