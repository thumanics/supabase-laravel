<?php

use App\Http\Controllers\Functions\InvokeEdgeFunctionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Edge Functions: /functions/v1/{name}[/{path}]
|--------------------------------------------------------------------------
| The Supabase layout (supabase-js `functions.invoke`), outside the /api
| prefix. The `api` group (rate limiter, access tokens, maintenance), then
| the caller is resolved when it presents credentials, as for the public
| tables of the Data API: the controller decides with the function's
| `verify_jwt`. Any method; everything after the name goes to the function.
*/
Route::any('functions/v1/{name}/{path?}', InvokeEdgeFunctionController::class)
    ->where(['name' => '[A-Za-z0-9_-]+', 'path' => '.*'])
    ->middleware(['api', 'rest.optional-auth:sanctum', 'user.is.blocked', 'otp.verified'])
    ->name('functions.invoke');
