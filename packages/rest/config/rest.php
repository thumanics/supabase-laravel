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
    | Upper bound of rows per response (PostgREST's db-max-rows), applied
    | together with the controller's Orion maxLimit(). null: no global bound.
    */
    'max_rows' => 1000,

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
