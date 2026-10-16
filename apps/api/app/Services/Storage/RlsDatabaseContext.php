<?php

declare(strict_types=1);

namespace App\Services\Storage;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Storage\Contracts\DatabaseContext;

/**
 * Adapter between packages/storage and packages/rls (the two packages do not
 * know each other): the storage package loads buckets as the service role
 * and writes signed uploads as their signer, through the rls contexts.
 *
 * Bound by config/supabase-storage.php (`rls.context`).
 */
final class RlsDatabaseContext implements DatabaseContext
{
    public function __construct(private readonly RlsManager $rls) {}

    public function asService(Closure $callback): mixed
    {
        return $this->rls->asService($callback);
    }

    public function asUser(Authenticatable $user, Closure $callback): mixed
    {
        return $this->rls->asUser($user, $callback);
    }
}
