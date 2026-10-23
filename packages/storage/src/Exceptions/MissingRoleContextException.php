<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Exceptions;

use RuntimeException;

/**
 * The RLS mode of the storage is on but a decision was asked outside of a
 * switched database role (the `rls` middleware is missing, or the rls
 * package is disabled with RLS_ENABLED=false): every decision is refused.
 * Logged as a warning, thrown when APP_DEBUG is on so that the
 * misconfiguration does not hide behind 403 / 404 answers.
 */
class MissingRoleContextException extends RuntimeException
{
    public static function make(): self
    {
        return new self(
            'supabase-storage: the RLS mode is enabled (supabase-storage.rls.enabled, SUPABASE_STORAGE_RLS) but the'
            .' storage query does not run under a switched database role, so every storage decision is refused.'
            .' Enable the rls package (RLS_ENABLED=true) and keep its middleware on the storage routes'
            .' (supabase-storage.rls.middleware), wrap code run outside of a request in Rls::asUser() / Rls::asService(),'
            .' or set SUPABASE_STORAGE_RLS=false to use the Laravel policies.'
        );
    }
}
