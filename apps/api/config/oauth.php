<?php

return [

    /*
    |--------------------------------------------------------------------------
    | OAuth 2.1 authorization server (authorization code + PKCE S256)
    |--------------------------------------------------------------------------
    | The access tokens it issues are rows of `access_tokens` (`sl_oat_…`), so the
    | scopes, restrictions and revocations of the personal access tokens apply.
    */

    /** Master switch of every /oauth/* endpoint and of the discovery documents. */
    'enabled' => (bool) env('OAUTH_ENABLED', true),

    /** Issuer identifier; empty: the scheme and host of the request. */
    'issuer' => env('OAUTH_ISSUER', ''),

    /** Lifetime of an access token, in seconds (1 hour). */
    'access_token_ttl' => (int) env('OAUTH_ACCESS_TOKEN_TTL', 3600),

    /** Lifetime of a refresh token, in days (renewed on every rotation). */
    'refresh_token_days' => (int) env('OAUTH_REFRESH_TOKEN_DAYS', 30),

    /** Lifetime of an authorization code, in seconds. */
    'auth_code_ttl' => (int) env('OAUTH_AUTH_CODE_TTL', 60),

    /** Scopes given when a client asks for none. */
    'default_scopes' => ['mcp', 'rest:read', 'storage:read'],

    /*
    | Dynamic client registration (RFC 7591): public clients only.
    */
    'registration' => [
        'enabled' => (bool) env('OAUTH_DYNAMIC_REGISTRATION', true),

        /** Requests per minute and per address. */
        'rate_limit' => (int) env('OAUTH_REGISTRATION_RATE_LIMIT', 10),
        'daily_limit' => (int) env('OAUTH_REGISTRATION_DAILY_LIMIT', 50),

        /** Dynamically registered clients standing at the same time. */
        'max_clients' => (int) env('OAUTH_REGISTRATION_MAX_CLIENTS', 1000),

        /** The scopes a dynamically registered client may ask for (never an administrator scope). */
        'scopes' => ['mcp', 'rest:read', 'rest:write', 'storage:read', 'storage:write'],
    ],
];
