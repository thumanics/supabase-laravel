<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Data API (PostgREST dialect) on top of Orion
    |--------------------------------------------------------------------------
    |
    | Every exposed table answers at /{prefix}/{table}. Exposure is opt-in:
    | a table that is not listed in `resources` answers 404 (PGRST205).
    |
    */

    'enabled' => env('REST_ENABLED', true),

    'prefix' => 'rest/v1',

    /*
    | Middleware of every /rest/v1 route. `rest.errors` should stay first: it
    | turns any error into the PostgREST shape {code, details, hint, message}.
    */
    'middleware' => ['rest.errors', 'api'],

    /*
    | Added for tables that are not public: authentication and the app's own
    | gates (blocked account, second factor...).
    */
    'auth_middleware' => ['auth:sanctum'],

    /*
    | Added for tables marked `public`: anonymous callers are let through,
    | authenticated ones are resolved so policies see them.
    */
    'public_middleware' => ['rest.optional-auth:sanctum'],

    /*
    | Administration endpoints of the Studio (GET /{prefix}/admin/tables and
    | /{prefix}/admin/tables/{table}/policies): the roles
    | (spatie/laravel-permission `hasAnyRole`) allowed to describe every
    | exposed table and read its row policies. The routes carry
    | `auth_middleware`; the Form Request refuses anybody else (403, 42501).
    */
    'admin_roles' => ['admin'],

    /*
    | Row Level Security hook. Middleware appended after the authentication
    | stack on every table, e.g. ['rls'] once a package provides it (opens the
    | transaction, SET LOCAL ROLE, set_config('request.jwt.claims', ...)).
    | The Data API runs each request in a transaction on the model's
    | connection; it nests inside the one opened by such a middleware.
    */
    'rls_middleware' => [],

    /*
    | Read replica, like Supabase's API load balancer. Name of a database
    | connection (e.g. 'pgsql_read') that receives the safe reads: GET and
    | HEAD on a table or a view of the default connection, and the queries
    | of the GraphQL endpoint. null (default): everything runs on the
    | primary, with no extra work.
    |
    | Always on the primary: every write, the RPC functions, a read made in a
    | request that also writes (`Prefer: return=representation`, the rows a
    | GraphQL mutation returns), and any request that carries the header
    |
    |   Prefer: read=primary
    |
    | The read runs on the replica in a transaction that carries the role
    | and the claims set by `rls_middleware`, so Row Level Security answers
    | there what it answers on the primary; with an `rls_middleware` that
    | is not the one of supabase-laravel/rls the replica is not used.
    |
    | A replica that fails (unreachable, lost, read-only or recovery
    | conflict) gives the read back to the primary and is left alone for 30
    | seconds (cache), with one warning in the log per period. With
    | `app.debug` the response says where it was read: `X-Read-From:
    | replica|primary`.
    */
    'read_connection' => env('REST_READ_CONNECTION'),

    /*
    | Read-your-writes: a replica is a few milliseconds late. After a write
    | through the Data API, the caller (the account, else the token or API
    | key, else the address) reads from the primary for this many seconds
    | (cache: one write per writing request, one read per reading request,
    | only when `read_connection` is set). 0: never.
    */
    'read_primary_after_write_seconds' => (int) env('REST_READ_PRIMARY_AFTER_WRITE_SECONDS', 5),

    /*
    | `statement_timeout` (milliseconds) of the transaction every request of
    | the Data API runs in, tables and functions, on the primary and on the
    | replica (PostgreSQL only; `set local`, so nothing stays on the
    | connection). The filters run what the client wrote (`match`, `fts`,
    | embeds): past this time PostgreSQL cancels the statement and the
    | request answers 57014. 0: no limit (the one of the database role, if
    | any, applies).
    */
    'statement_timeout_ms' => (int) env('REST_STATEMENT_TIMEOUT_MS', 8000),

    /*
    | Upper bound of rows per response (PostgREST's db-max-rows), applied
    | together with the controller's Orion maxLimit(). null: no global bound.
    */
    'max_rows' => 1000,

    /*
    | Schemas a request may address with `Accept-Profile` (GET, HEAD) or
    | `Content-Profile` (other verbs), the first one being the default. The
    | header only chooses among the tables and functions declared below
    | (their `schema` option, the default schema when absent); another
    | schema answers 406 (PGRST106).
    */
    'schemas' => ['public'],

    /*
    | SQL functions served at /{prefix}/rpc/{name}. Like the tables, exposure
    | is opt-in: a function that is not listed answers 404 (PGRST202).
    |
    |   'search_posts' => [
    |       'arguments' => ['term' => 'text', 'tags' => 'text[]', 'max'],
    |                                      // names, optionally `name => SQL type`
    |       'optional' => ['max'],         // arguments with a DEFAULT
    |       'volatility' => 'stable',      // 'volatile' (default): POST only;
    |                                      // 'stable' | 'immutable': GET too
    |       'returns' => 'setof',          // 'scalar' (default) | 'setof' | 'void'
    |       'columns' => ['id', 'title'],  // setof: columns `select=`, the
    |                                      // filters and `order=` may name
    |       'public' => false,             // true: callable without an account (role anon)
    |       'schema' => 'public',          // one of `schemas`
    |   ],
    |
    | A call runs under the caller's role (`rls_middleware`): SECURITY
    | INVOKER functions obey Row Level Security, and the role needs EXECUTE
    | on the function. Without a switched role the call is refused, unless
    | the entry says 'role_switch' => false (the function then runs under
    | the role the application connects with: reserve it to functions that
    | are safe for every caller).
    */
    'functions' => [],

    /*
    | OpenAPI document served at GET /{prefix}/ (PostgREST's root endpoint):
    |
    |   'follow-privileges'  only the tables the caller may list: anonymous
    |                        callers see the `public` tables whose policy lets
    |                        guests list them, signed-in callers the tables
    |                        whose policy grants them viewAny;
    |   'disabled'           404.
    |
    | Tables missing from `resources` never appear. The full document and the
    | TypeScript types come from `php artisan rest:openapi [--types=...]`.
    */
    'openapi_mode' => env('REST_OPENAPI_MODE', 'follow-privileges'),

    /*
    | Exposed tables. Either an Orion controller:
    |
    |   'categories' => App\Http\Controllers\CategoryController::class,
    |
    | or an array with options:
    |
    |   'menus' => [
    |       'controller' => App\Http\Controllers\ManageMenuController::class,
    |       'public' => false,             // anonymous access (policies still apply)
    |       'parameter' => 'menu',         // Orion route parameter (default: singular)
    |       'middleware' => ['invalidate.menu.cache'],
    |   ],
    |
    | or a model and its policy, served by a generated Orion controller:
    |
    |   'countries' => [
    |       'model' => App\Models\Country::class,
    |       'policy' => App\Policies\CountryPolicy::class,
    |       'filterable' => ['country_code'], 'sortable' => ['country_name'],
    |       'includes' => [], 'max_limit' => 100,
    |   ],
    */
    'resources' => [],

];
