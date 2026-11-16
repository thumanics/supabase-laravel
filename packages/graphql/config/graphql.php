<?php

return [

    /*
    |--------------------------------------------------------------------------
    | GraphQL API (pg_graphql equivalent) on top of the Data API
    |--------------------------------------------------------------------------
    |
    | One endpoint, POST /{path}, whose schema is generated from the tables
    | registered in `rest.resources`. Every field is executed by the Data
    | API's own services (Orion policies, Form Requests, hooks, whitelists)
    | inside the same Row Level Security context: GraphQL never reaches a
    | table, a column or a row that /rest/v1 would refuse.
    |
    | When false the route is not registered (404).
    |
    */

    'enabled' => env('GRAPHQL_ENABLED', true),

    'path' => 'graphql/v1',

    /*
    | Middleware of the endpoint, before the authentication and Row Level
    | Security stacks taken from the Data API (`rest.public_middleware`,
    | `rest.auth_middleware`, `rest.rls_middleware`).
    */
    'middleware' => ['api'],

    /*
    | Requests per minute and per caller (account, or IP address for an
    | anonymous caller), on top of the limiters of `middleware`.
    */
    'rate_limit' => (int) env('GRAPHQL_RATE_LIMIT', 120),

    /*
    | Introspection (`__schema`, `__type`) describes every exposed table to
    | whoever may call the endpoint, anonymous callers included. Off by
    | default in production.
    */
    'introspection' => env('GRAPHQL_INTROSPECTION', env('APP_ENV', 'production') !== 'production'),

    /*
    | Query limits, checked before anything is executed. The complexity of a
    | field is 1, plus its selection multiplied by the page size for a
    | collection. 0 disables a limit. The standard introspection query is 13
    | levels deep.
    */
    'max_depth' => (int) env('GRAPHQL_MAX_DEPTH', 15),

    'max_complexity' => (int) env('GRAPHQL_MAX_COMPLEXITY', 5000),

    /*
    | Rows of a collection when `first` is not given, and the hard upper
    | bound of `first` (a larger value is lowered to it). The Data API's own
    | bounds (`rest.max_rows`, the controller's maxLimit()) apply as well.
    */
    'default_page_size' => 30,

    'max_page_size' => 100,

    /*
    | Upper bound of the rows read by ONE batched relation query (the rows
    | related to every parent of the page). Beyond it the field answers with
    | an error instead of a truncated list.
    */
    'max_related_rows' => 1000,

    // Operations accepted in one HTTP request (a JSON list). The rate limit
    // and the complexity cap are per operation: a batch multiplies them.
    'max_batch' => 1,

    /*
    | The generated schema is cached in a PHP file, built on the first
    | request. It is cleared after every migration run; rebuild it by hand
    | with `php artisan lighthouse:clear-cache` (or `lighthouse:cache`) after
    | changing `rest.resources`, a controller's whitelists or a model's
    | hidden/fillable attributes.
    */
    'schema_cache' => [
        'enable' => env('GRAPHQL_SCHEMA_CACHE', ! in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
        'path' => env('GRAPHQL_SCHEMA_CACHE_PATH', base_path('bootstrap/cache/graphql-schema.php')),
    ],

];
