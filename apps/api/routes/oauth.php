<?php

use App\Http\Controllers\OAuth\AuthorizationController;
use App\Http\Controllers\OAuth\MetadataController;
use App\Http\Controllers\OAuth\RegistrationController;
use App\Http\Controllers\OAuth\TokenController;
use App\Http\Middleware\OAuthCors;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| OAuth 2.1 authorization server (protocol endpoints, outside /api)
|--------------------------------------------------------------------------
| Loaded by bootstrap/app.php inside the `api` middleware group: EnforceAccessToken
| sees them and refuses every token (they are neither mapped by AccessTokenScopes
| nor open to it, see AccessTokenScopes::neverWithToken). The endpoints that need
| the user's session (consent context, decision, authorized applications) are
| under /api/oauth in routes/api.php.
*/
Route::middleware('api')->group(function () {
    Route::get('/oauth/authorize', [AuthorizationController::class, 'authorize'])->middleware('throttle:60,1')->name('oauth.authorize');

    Route::middleware([OAuthCors::class])->group(function () {
        Route::match(['POST', 'OPTIONS'], '/oauth/token', [TokenController::class, 'token'])->middleware('throttle:60,1')->name('oauth.token');
        Route::match(['POST', 'OPTIONS'], '/oauth/revoke', [TokenController::class, 'revoke'])->middleware('throttle:60,1')->name('oauth.revoke');
        Route::match(['POST', 'OPTIONS'], '/oauth/register', [RegistrationController::class, 'register'])->middleware('throttle:oauth-register')->name('oauth.register');

        Route::match(['GET', 'OPTIONS'], '/.well-known/oauth-authorization-server', [MetadataController::class, 'authorizationServer'])->middleware('throttle:120,1')->name('oauth.metadata');
        Route::match(['GET', 'OPTIONS'], '/.well-known/oauth-protected-resource', [MetadataController::class, 'protectedResource'])->middleware('throttle:120,1')->name('oauth.resource');
        Route::match(['GET', 'OPTIONS'], '/.well-known/oauth-protected-resource/api/mcp', [MetadataController::class, 'protectedResource'])->middleware('throttle:120,1')->name('oauth.resource.mcp');
    });
});
