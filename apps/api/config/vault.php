<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Secrets vault (Studio > Coffre de secrets)
    |--------------------------------------------------------------------------
    |
    | Envelope encryption: every secret version has its own random data key,
    | itself encrypted ("wrapped") by the master key. The master key is
    | VAULT_KEY when set (any string of 32 characters or more, or base64: the
    | key actually used is derived from it with HKDF), otherwise it is derived
    | from APP_KEY with HKDF under a vault-specific label. Rotating the master
    | key only re-wraps the data keys (`php artisan vault:rotate-key`): put the
    | former key(s) in VAULT_PREVIOUS_KEYS (comma separated) — and
    | APP_PREVIOUS_KEYS counts too — until the command has run.
    |
    */
    'key' => env('VAULT_KEY'),

    'previous_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('VAULT_PREVIOUS_KEYS', ''))))),

    /** Encrypted previous versions kept per secret (for rollback). */
    'versions_kept' => (int) env('VAULT_VERSIONS_KEPT', 5),

    /** A system component's read is logged at most once per window (seconds). */
    'system_read_log_window' => 300,

    /** Seconds a revealed value stays on screen in the Studio. */
    'reveal_seconds' => 30,
];
