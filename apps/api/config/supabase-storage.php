<?php

use App\Services\Storage\RlsDatabaseContext;

/*
|--------------------------------------------------------------------------
| packages/storage, application overrides
|--------------------------------------------------------------------------
|
| Merged over packages/storage/config/supabase-storage.php: a top-level key
| defined here replaces the package one, every other key keeps the package
| value.
|
| RLS mode (phase 6): the authenticated /storage/v1 routes run under the
| `rls` middleware (SET LOCAL ROLE authenticated + claims) and the row
| policies of the migration add_rls_policies_to_storage_tables decide who
| reads and writes which bucket / object. Public and signed URL routes stay
| outside the user's context (bucket flag or signature checked by the
| controller). SUPABASE_STORAGE_RLS=false falls back to the Laravel policies.
*/
return [

    /*
    | The authenticated /storage/v1 routes need what the data API needs: an
    | account that is not blocked, a verified e-mail and the second factor of
    | the session. With `auth:sanctum` alone, a session that only knew the
    | password (code still pending) read and deleted private objects.
    */
    'routes' => [
        'enabled' => true,
        'prefix' => env('SUPABASE_STORAGE_PREFIX', 'storage/v1'),
        'middleware' => ['api', 'feature:storage'],
        'auth_middleware' => ['auth:sanctum', 'user.is.blocked', 'verified', 'otp.verified'],
    ],

    'rls' => [
        'enabled' => (bool) env('SUPABASE_STORAGE_RLS', true),
        'middleware' => ['rls'],
        'authorizer' => null,
        'context' => RlsDatabaseContext::class,
    ],

];
