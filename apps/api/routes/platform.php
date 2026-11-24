<?php

use App\Http\Controllers\Platform\DomainsController;
use App\Http\Controllers\Platform\OperationsController;
use App\Http\Controllers\Platform\OriginsController;
use App\Http\Controllers\Platform\ProjectsController;
use App\Http\Middleware\AuthenticatePlatformKey;
use App\Http\Middleware\EnsurePlatformConsole;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Platform management API (restricted version), /platform/v1
|--------------------------------------------------------------------------
| Loaded by bootstrap/app.php OUTSIDE the `api` group: no session, no Sanctum,
| no personal or OAuth token (EnforceAccessToken does not run here). Served on
| the console host in registry mode only; authenticated by a platform API key.
*/
Route::prefix('platform/v1')
    // No IP limiter in front of the key check: behind a proxy every caller
    // shares one address, and anonymous traffic would lock the operator out.
    // AuthenticatePlatformKey limits per key, and failed attempts per address.
    ->middleware([EnsurePlatformConsole::class, AuthenticatePlatformKey::class])
    ->group(function () {
        Route::get('projects', [ProjectsController::class, 'index']);
        Route::post('projects', [ProjectsController::class, 'store']);
        Route::get('projects/{ref}', [ProjectsController::class, 'show']);
        Route::delete('projects/{ref}', [ProjectsController::class, 'destroy']);
        Route::post('projects/{ref}/migrate', [ProjectsController::class, 'migrate']);
        Route::get('operations/{id}', [OperationsController::class, 'show']);
        Route::post('projects/{ref}/suspend', [ProjectsController::class, 'suspend']);
        Route::post('projects/{ref}/resume', [ProjectsController::class, 'resume']);

        Route::get('projects/{ref}/domains', [DomainsController::class, 'index']);
        Route::post('projects/{ref}/domains', [DomainsController::class, 'store']);
        Route::delete('projects/{ref}/domains/{id}', [DomainsController::class, 'destroy']);

        Route::get('projects/{ref}/origins', [OriginsController::class, 'index']);
        Route::post('projects/{ref}/origins', [OriginsController::class, 'store']);
        Route::delete('projects/{ref}/origins/{id}', [OriginsController::class, 'destroy']);
    });
