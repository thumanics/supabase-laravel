<?php

use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CountryController;
use App\Http\Controllers\ManageMenuController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\RolesController;
use App\Http\Controllers\UsersController;

/*
|--------------------------------------------------------------------------
| Data API: /rest/v1/{table} (supabase-laravel/rest)
|--------------------------------------------------------------------------
|
| PostgREST/supabase-js dialect on top of the Orion controllers that already
| serve /api. Policies, Form Requests, hooks, resources and the
| filterableBy/sortableBy/includes whitelists of each controller apply.
| Defaults and every option: packages/rest/config/rest.php.
|
*/

return [

    'enabled' => env('REST_ENABLED', true),

    'prefix' => 'rest/v1',

    'middleware' => ['rest.errors', 'api'],

    // Same gates as the authenticated /api routes.
    'auth_middleware' => ['auth:sanctum', 'user.is.blocked', 'verified', 'otp.verified', 'language'],

    'public_middleware' => ['rest.optional-auth:sanctum', 'user.is.blocked', 'otp.verified', 'language'],

    // Studio (phase 9): GET /rest/v1/admin/tables and .../{table}/policies,
    // the table editor's catalogue. Administrators only.
    'admin_roles' => ['admin'],

    // Row Level Security, phase 4: add the `rls` middleware of packages/rls here.
    'rls_middleware' => ['rls'],

    // statement_timeout (ms) of the transaction of every /rest/v1 request:
    // a filter written by the client (match, fts, embeds) is cancelled past
    // it (57014). 0: no limit. Details: packages/rest/config/rest.php.
    'statement_timeout_ms' => (int) env('REST_STATEMENT_TIMEOUT_MS', 8000),

    // Read replica (REST_READ_CONNECTION=pgsql_read, with DB_READ_HOST): the
    // GETs of /rest/v1 and the GraphQL queries are read there, under the
    // caller's role and claims; writes, RPC, `Prefer: read=primary` and the
    // reads of a caller who wrote in the last seconds stay on the primary.
    // null: everything on the primary. Details: packages/rest/config/rest.php.
    'read_connection' => env('REST_READ_CONNECTION'),

    'read_primary_after_write_seconds' => (int) env('REST_READ_PRIMARY_AFTER_WRITE_SECONDS', 5),

    'max_rows' => 1000,

    // Schemas `Accept-Profile` / `Content-Profile` may name (first: default).
    'schemas' => ['public'],

    // SQL functions served at /rest/v1/rpc/{name}, opt-in like the tables:
    // name => [arguments, optional, volatility, returns, columns, public,
    // schema]. They run under the caller's role (`rls`). Format and security
    // notes: packages/rest/config/rest.php and packages/rest/README.md.
    'functions' => [],

    // GET /rest/v1/: OpenAPI document limited to the tables the caller may
    // list ('follow-privileges') or 'disabled'. Types for apps/web:
    // php artisan rest:openapi --types=../web/src/app/core/data-client/database.types.ts
    'openapi_mode' => env('REST_OPENAPI_MODE', 'follow-privileges'),

    // POST /rest/v1/rpc/match_{table}: `query_text` is sent to the embedding
    // provider (billed per token) and the function of a `public` table is
    // reachable without an account. Longer texts answer 400 (22023). The
    // `api` limiter exempts guests: when a public table carries a vector
    // column, put a throttle in front of it (e.g. 'throttle:60,1' in
    // `public_middleware`, see packages/rest/README.md).
    'rpc' => [
        'query_text_max_length' => (int) env('REST_RPC_QUERY_TEXT_MAX_LENGTH', 8000),
    ],

    'resources' => [
        'users' => UsersController::class,
        'roles' => RolesController::class,
        'permissions' => PermissionController::class,
        'categories' => CategoryController::class,
        'countries' => CountryController::class,
        'menus' => [
            'controller' => ManageMenuController::class,
            'middleware' => ['invalidate.menu.cache'],
        ],
        'modules' => ModuleController::class,
    ],

];
