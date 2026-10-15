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

    // Row Level Security, phase 4: add the `rls` middleware of packages/rls here.
    'rls_middleware' => ['rls'],

    'max_rows' => 1000,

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
