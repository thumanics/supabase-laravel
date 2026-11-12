<?php

/*
| Application overrides of packages/auth/config/supabase-auth.php (merged key
| by key: `routes` below replaces the package's whole `routes` entry).
*/
return [

    'routes' => [
        'enabled' => env('AUTH_ROUTES_ENABLED', true),
        'prefix' => 'auth/v1',
        'middleware' => ['api'],
        'auth_middleware' => ['auth:sanctum'],
        // /auth/v1/admin/*: the administrator must not be blocked and must have
        // passed the second factor of the session. With `role:admin` alone, an
        // attacker holding only an administrator's password could reset that
        // account's factors (the sign-in is recent enough for auth.reauth) and
        // obtain a full administrator session.
        'admin_middleware' => ['role:admin', 'user.is.blocked', 'otp.verified'],
    ],

];
