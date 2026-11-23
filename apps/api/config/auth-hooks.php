<?php

/*
|--------------------------------------------------------------------------
| Auth hooks (Studio > Hooks d'authentification)
|--------------------------------------------------------------------------
|
| Each hook point is configured from the studio (table auth_hooks): on or
| off, a PostgreSQL function or a signed webhook, what happens when it
| fails. What is below are the limits no administrator changes from there.
|
*/

return [

    'postgres' => [
        // The role `schema.function(event jsonb)` runs as. Grant it EXECUTE on
        // the function and whatever the function reads; nothing else.
        'role' => env('AUTH_HOOKS_POSTGRES_ROLE', 'supabase_auth_admin'),
    ],

    'http' => [
        // A webhook is an https URL. Plain http is for a development machine only.
        'require_https' => (bool) env('AUTH_HOOKS_REQUIRE_HTTPS', true),

        // Loopback and private ranges are refused, on top of the addresses the
        // outbound guard always refuses (link-local, cloud metadata).
        'allow_private_networks' => (bool) env('AUTH_HOOKS_ALLOW_PRIVATE_NETWORKS', false),
    ],

    // Bounds of the per-hook timeout (milliseconds) and its default.
    'timeout_ms' => [
        'default' => 2000,
        'min' => 100,
        'max' => 10000,
    ],

    // Size limits: the answer of a hook, and the claims a hook may leave in
    // an access token (bytes of JSON).
    'max_response_bytes' => 65536,
    'max_claims_bytes' => 8192,

    'cache_ttl' => 300,

];
