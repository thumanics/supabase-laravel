<?php

use App\Http\Controllers\Platform\AuthController;
use App\Http\Controllers\Platform\DomainsController;
use App\Http\Controllers\Platform\OperationsController;
use App\Http\Controllers\Platform\OriginsController;
use App\Http\Controllers\Platform\ProjectAdminController;
use App\Http\Controllers\Platform\ProjectsController;
use App\Http\Controllers\Platform\SettingsController;
use App\Http\Middleware\AuthenticatePlatform;
use App\Http\Middleware\EnforcePlatformKeyScope;
use App\Http\Middleware\EnsurePlatformConsole;
use App\Http\Middleware\RequirePlatformReauth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Platform management API (restricted version), /platform/v1
|--------------------------------------------------------------------------
| Loaded by bootstrap/app.php OUTSIDE the `api` group: no session, no Sanctum,
| no personal or OAuth token (EnforceAccessToken does not run here). Served on
| the console host in registry mode only; authenticated by a platform API key
| or by the console session of a platform administrator (never a user of a
| project).
*/
Route::prefix('platform/v1')->middleware([EnsurePlatformConsole::class])->group(function () {
    // Sign-in of the platform administrators (console session). Limited per
    // address in the controller; `me` answers 401 to an anonymous console.
    Route::post('auth/login', [AuthController::class, 'login']);
    Route::post('auth/totp', [AuthController::class, 'totp']);
    Route::get('auth/me', [AuthController::class, 'me']);
});

Route::prefix('platform/v1')
    // No IP limiter in front of the authentication: behind a proxy every
    // caller shares one address, and anonymous traffic would lock the
    // operator out. AuthenticatePlatform limits per key or per session, and
    // failed attempts per address.
    ->middleware([EnsurePlatformConsole::class, AuthenticatePlatform::class, EnforcePlatformKeyScope::class])
    ->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/reauth', [AuthController::class, 'reauthenticate']);

        Route::get('projects', [ProjectsController::class, 'index']);
        Route::post('projects', [ProjectsController::class, 'store']);
        Route::get('projects/{ref}', [ProjectsController::class, 'show']);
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

        Route::get('projects/{ref}/operations', [ProjectAdminController::class, 'operations']);
        Route::get('projects/{ref}/keys', [ProjectAdminController::class, 'keys']);
        Route::get('projects/{ref}/limits', [ProjectAdminController::class, 'limits']);
        Route::get('projects/{ref}/usage', [ProjectAdminController::class, 'usage']);
        Route::get('projects/{ref}/backups', [ProjectAdminController::class, 'backups']);
        Route::post('projects/{ref}/backups', [ProjectAdminController::class, 'storeBackup']);
        Route::get('settings', [SettingsController::class, 'show']);

        // The project named by X-Project-Ref (a signed-in administrator only).
        Route::get('project', [ProjectAdminController::class, 'current']);

        // Sensitive: a console session must have re-authenticated recently; a
        // key reaches these routes only with the scope EnforcePlatformKeyScope maps.
        Route::middleware(RequirePlatformReauth::class)->group(function () {
            Route::delete('projects/{ref}', [ProjectsController::class, 'destroy']);
            Route::post('projects/{ref}/keys', [ProjectAdminController::class, 'storeKey']);
            Route::delete('projects/{ref}/keys/{id}', [ProjectAdminController::class, 'revokeKey']);
            Route::post('projects/{ref}/admins', [ProjectAdminController::class, 'storeAdmin']);
            Route::put('projects/{ref}/limits', [ProjectAdminController::class, 'updateLimits']);
            Route::put('settings', [SettingsController::class, 'update']);
        });
    });
