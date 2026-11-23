<?php

/*
|--------------------------------------------------------------------------
| Third-party authentication (Studio > Fournisseurs d'identité > Jetons tiers)
|--------------------------------------------------------------------------
|
| The issuers themselves are declared from the studio (table
| auth_third_party_issuers). A token of a trusted issuer authenticates a
| request of the surfaces below only, as a caller without any role of the
| application: the row policies of PostgreSQL decide, with its claims.
|
*/

return [

    'enabled' => (bool) env('THIRD_PARTY_AUTH_ENABLED', true),

    // Where a third-party token is accepted: the Data API (/rest/v1) and the
    // storage (/storage/v1). Everywhere else it is no credential at all.
    // Realtime is not one of them: its subscriptions, its private channels
    // (`private-realtime.user.{id}`), its Phoenix token and the re-reading of
    // a change for each listener are all keyed by the id of an account, which
    // a third-party caller does not have.
    'surfaces' => ['rest', 'storage'],

    // Clock difference tolerated on `exp`, `nbf` and `iat` (seconds).
    'leeway_seconds' => 30,

    // Application roles no token can ever carry, whatever an issuer is
    // allowed (the administrators of every `*.admin_roles` are added to them).
    'forbidden_roles' => ['admin', 'super-admin', 'super_admin', 'superadmin', 'administrator', 'service_role', 'supabase_admin', 'postgres'],

    // Largest token looked at (bytes).
    'max_token_bytes' => 16384,

];
