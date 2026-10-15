<?php

use Illuminate\Support\Facades\Route;

/*
 * This backend is a pure API for the SPA (self sign-up included: POST
 * /api/register). It used to ship a Blade backoffice (/dashboard, /profile,
 * /admin, /backoffice): those routes authenticated through the same session
 * as the SPA but outside the API pipeline, so they bypassed the OTP gate,
 * the blocked-account check and the role/policy layer (a password-only
 * session could e.g. delete its account through DELETE /profile), and the
 * welcome pages answered 500 (they linked to the removed Breeze `login`
 * route). They are no longer loaded.
 */
Route::get('/', function () {
    return response()->json(['name' => config('app.name')]);
});
