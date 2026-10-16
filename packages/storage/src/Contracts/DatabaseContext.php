<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Contracts;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Database role the storage code runs some queries under, so that the
 * package never depends on packages/rls (the application binds an adapter).
 *
 * - asService(): trusted reads that must not depend on the caller's row
 *   access. Used to load a bucket before an object operation: like Supabase
 *   Storage, which reads the bucket as superuser (limits, public flag) and
 *   lets the RLS policies of the objects decide the rest.
 * - asUser(): work done on behalf of a user outside of their request, i.e. a
 *   signed upload URL consumed without session, written as its signer.
 *
 * The default implementation (DirectDatabaseContext) runs the callbacks
 * as they are, which is right for the policy mode (no RLS context).
 */
interface DatabaseContext
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function asService(Closure $callback): mixed;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function asUser(Authenticatable $user, Closure $callback): mixed;
}
