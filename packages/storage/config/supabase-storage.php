<?php

$storageDriver = env('SUPABASE_STORAGE_DRIVER', env('FILESYSTEM_DISK') === 's3' ? 's3' : 'local');

return [

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | The API is served under `prefix` (Supabase layout: /storage/v1/...).
    | `middleware` wraps every route (the `api` group gives Sanctum's stateful
    | SPA pipeline and the api rate limiter). `auth_middleware` is added on the
    | routes that need a signed-in user; public and signed-URL routes skip it.
    */
    'routes' => [
        'enabled' => true,
        'prefix' => env('SUPABASE_STORAGE_PREFIX', 'storage/v1'),
        'middleware' => ['api'],
        'auth_middleware' => ['auth:sanctum'],
    ],

    /*
    |--------------------------------------------------------------------------
    | RLS extension point
    |--------------------------------------------------------------------------
    |
    | When `enabled`, `middleware` (e.g. the `rls` alias of packages/rls, which
    | opens a transaction with SET LOCAL ROLE + request.jwt.claims) is appended
    | to the authenticated routes and the authorizer below is resolved instead
    | of the policy based one (null = Authorization\RlsAuthorizer). `context`
    | implements Contracts\DatabaseContext: the service role used to load
    | buckets and the signer's role used by signed upload URLs (null = no role
    | switch). Nothing in this package depends on packages/rls: the
    | application binds the adapter (apps/api: App\Services\Storage\RlsDatabaseContext).
    */
    'rls' => [
        'enabled' => (bool) env('SUPABASE_STORAGE_RLS', false),
        'middleware' => ['rls'],
        'authorizer' => null,
        'context' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Flysystem disk
    |--------------------------------------------------------------------------
    |
    | `disk` is the name of a filesystems disk. When it is not declared in
    | config/filesystems.php the provider registers it from `disk_config`:
    | local in tests, S3/MinIO in dev (AWS_* variables of apps/api/.env.example).
    | Object keys on the disk never contain client input: `objects/ab/<uuid>`.
    */
    'disk' => env('SUPABASE_STORAGE_DISK', 'supabase-storage'),

    'disk_config' => $storageDriver === 's3' ? [
        'driver' => 's3',
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
        'bucket' => env('SUPABASE_STORAGE_S3_BUCKET', env('AWS_BUCKET')),
        'endpoint' => env('AWS_ENDPOINT'),
        'use_path_style_endpoint' => (bool) env('AWS_USE_PATH_STYLE_ENDPOINT', false),
        'root' => env('SUPABASE_STORAGE_S3_ROOT', 'storage'),
        'visibility' => 'private',
        'throw' => true,
    ] : [
        'driver' => 'local',
        'root' => storage_path('app/supabase-storage'),
        'visibility' => 'private',
        'throw' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    */

    // Global ceiling; a bucket `file_size_limit` can only lower it.
    'max_file_size' => (int) env('SUPABASE_STORAGE_MAX_FILE_SIZE', 50 * 1024 * 1024),

    // Ceiling for the size of every object together, in bytes (null: none). In a
    // multi-project installation the platform sets it per project.
    'max_total_bytes' => env('SUPABASE_STORAGE_MAX_TOTAL_BYTES') === null ? null : (int) env('SUPABASE_STORAGE_MAX_TOTAL_BYTES'),

    // Maximum length of an object name, in bytes (Supabase: 1024).
    'max_name_length' => 1024,

    // Default Cache-Control max-age (seconds) when the client sends none.
    'default_cache_control' => 3600,

    // Signed URLs: HMAC secret (defaults to a key derived from APP_KEY) and
    // the longest lifetime a client may request.
    'signing_key' => env('SUPABASE_STORAGE_SIGNING_KEY'),
    'signed_url_max_ttl' => (int) env('SUPABASE_STORAGE_SIGNED_URL_MAX_TTL', 7 * 24 * 3600),
    'signed_upload_url_ttl' => 2 * 3600,

    // Auth user provider used to load the signer of an upload URL.
    'user_provider' => env('SUPABASE_STORAGE_USER_PROVIDER', 'users'),

    // Maximum number of entries returned by POST /object/list/{bucket}.
    'list_max_limit' => 1000,

    /*
    | Sniffed MIME types refused in every bucket, whatever the bucket allows:
    | they would execute in the browser if served from the API origin. Same
    | list as apps/api config/uploads.php.
    */
    'denied_mime_types' => [
        'text/html',
        'application/xhtml+xml',
        'image/svg+xml',
        'text/xml',
        'application/xml',
        'text/x-php',
        'application/x-httpd-php',
        'application/x-php',
        'text/javascript',
        'application/javascript',
        'application/x-sh',
        'application/x-executable',
        'application/x-dosexec',
        'application/x-msdownload',
    ],

    /*
    |--------------------------------------------------------------------------
    | Resumable uploads (TUS 1.0.0: core, creation, termination, expiration)
    |--------------------------------------------------------------------------
    |
    | Same model as apps/api FileUploadController: every PATCH body is a
    | bounded chunk stored on the private disk, chunks are assembled under a
    | lock once the declared length is reached, then the real MIME type is
    | sniffed before the object is created.
    */
    'resumable' => [
        'enabled' => true,
        'chunk_max_bytes' => (int) env('SUPABASE_STORAGE_CHUNK_MAX_BYTES', 6 * 1024 * 1024),
        'max_pending_per_user' => 10,
        'ttl_minutes' => 24 * 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Object references and orphans (Concerns\HasStorageObjects)
    |--------------------------------------------------------------------------
    |
    | Entities attach objects through the `storage_object_links` table. An
    | object of one of `pruned_buckets` that no entity links any more
    | (uploaded, or detached by a replacement, more than `orphan_ttl_hours`
    | ago) is deleted by `php artisan storage:prune-orphans`. Buckets that
    | are not listed are never pruned: their objects may live without a link.
    */
    'links' => [
        'orphan_ttl_hours' => (int) env('SUPABASE_STORAGE_ORPHAN_TTL_HOURS', 24),
        'pruned_buckets' => array_values(array_filter(array_map('trim', explode(',', (string) env('SUPABASE_STORAGE_PRUNED_BUCKETS', ''))))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Image transformations
    |--------------------------------------------------------------------------
    |
    | `transformer` must implement Contracts\ImageTransformer; null picks the
    | built-in GD transformer when ext-gd is loaded (no-op otherwise).
    */
    'image_transformation' => [
        'enabled' => true,
        'transformer' => null,
        'max_dimension' => 2500,
        'max_source_pixels' => 25_000_000,
        'default_quality' => 80,
        // Transformed copies are kept on the storage disk (per object version
        // and options) and dropped with the version they derive from.
        'cache' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | S3 compatible endpoint ({prefix}/s3)
    |--------------------------------------------------------------------------
    |
    | Path-style S3 protocol signed with AWS Signature Version 4, for the S3
    | tools of a client (rclone, aws-cli). `region` is the one clients must
    | sign for. `resolver` (Contracts\S3CredentialResolver) finds an access
    | key; without one no key exists and every request is refused.
    | `clock_skew`: seconds a request may be away from the server clock.
    */
    's3' => [
        'enabled' => (bool) env('SUPABASE_STORAGE_S3', true),
        'region' => env('SUPABASE_STORAGE_S3_REGION', 'us-east-1'),
        'resolver' => null,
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
        // ListObjects with a delimiter: common prefixes looked up per call
        // (one bounded query each); the listing is truncated after them.
        'list_max_prefixes' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Administrators
    |--------------------------------------------------------------------------
    |
    | Users holding one of these roles (spatie/laravel-permission `hasAnyRole`)
    | manage buckets and bypass object ownership. Bind your own
    | Contracts\AdminResolver to change the rule.
    */
    'admin_roles' => ['admin'],

];
