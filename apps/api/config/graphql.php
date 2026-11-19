<?php

/*
|--------------------------------------------------------------------------
| GraphQL API: POST /graphql/v1 (packages/graphql, nuwave/lighthouse)
|--------------------------------------------------------------------------
|
| The pg_graphql equivalent: a schema generated from the tables of
| config/rest.php, executed by the Data API's own services (Orion policies,
| Form Requests, hooks, whitelists) under the same Row Level Security
| context. Authentication, gates and RLS come from `rest.public_middleware`,
| `rest.auth_middleware` and `rest.rls_middleware`.
| Defaults and every option: packages/graphql/config/graphql.php.
|
*/

return [

    // false: the route is not registered (404).
    'enabled' => env('GRAPHQL_ENABLED', true),

    'path' => 'graphql/v1',

    'middleware' => ['api', 'feature:graphql'],

    // Requests per minute and per caller, on top of the `api` limiter.
    'rate_limit' => (int) env('GRAPHQL_RATE_LIMIT', 120),

    // `__schema` / `__type`: off by default in production.
    'introspection' => env('GRAPHQL_INTROSPECTION', env('APP_ENV', 'production') !== 'production'),

    'max_depth' => (int) env('GRAPHQL_MAX_DEPTH', 15),

    'max_complexity' => (int) env('GRAPHQL_MAX_COMPLEXITY', 5000),

    'default_page_size' => 30,

    'max_page_size' => 100,

    'max_related_rows' => 1000,

    // Operations accepted in one HTTP request (a JSON list). The rate limit
    // and the complexity cap are per operation: a batch multiplies them.
    'max_batch' => 1,

    // Cleared after every migration run; by hand: php artisan lighthouse:clear-cache.
    'schema_cache' => [
        'enable' => env('GRAPHQL_SCHEMA_CACHE', ! in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
        'path' => env('GRAPHQL_SCHEMA_CACHE_PATH', base_path('bootstrap/cache/graphql-schema.php')),
    ],

];
