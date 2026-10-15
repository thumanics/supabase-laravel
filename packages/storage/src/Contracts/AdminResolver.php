<?php

namespace SupabaseLaravel\Storage\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Decides who administrates storage (manages buckets, bypasses ownership).
 */
interface AdminResolver
{
    public function isAdmin(?Authenticatable $user): bool;
}
