<?php

use App\Services\Storage\RlsDatabaseContext;
use App\Services\Storage\VaultS3Credentials;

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

    /*
    | S3 compatible endpoint (/storage/v1/s3): the access keys are made in
    | Studio > Stockage > Accès S3, their secret lives in the vault.
    */
    's3' => [
        'enabled' => (bool) env('SUPABASE_STORAGE_S3', true),
        'region' => env('SUPABASE_STORAGE_S3_REGION', 'us-east-1'),
        'resolver' => VaultS3Credentials::class,
        'clock_skew' => 15 * 60,
        'presigned_max_ttl' => 7 * 24 * 3600,
        'multipart' => [
            'max_pending' => 20,
            'ttl_hours' => 24,
        ],
        // Requests per minute: of one access key from one address, and of
        // one address without a verified signature. Over it: 503 SlowDown.
        'rate_limit' => [
            'per_minute' => (int) env('SUPABASE_STORAGE_S3_RATE_LIMIT', 1200),
            'unsigned_per_minute' => (int) env('SUPABASE_STORAGE_S3_UNSIGNED_RATE_LIMIT', 60),
        ],
        'list_max_prefixes' => 100,
    ],

];
