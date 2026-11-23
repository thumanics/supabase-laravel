<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Scoped personal access tokens (`sl_pat_…`)
    |--------------------------------------------------------------------------
    */

    /** Longest lifetime of a token, in days (an expiry is required). */
    'max_days' => 365,

    /** Active tokens per user. */
    'max_per_user' => 25,

    /** Requests per minute and per token. */
    'rate_limit' => (int) env('ACCESS_TOKENS_RATE_LIMIT', 120),

    /**
     * The address allowlist of a token compares the address Laravel sees
     * (`$request->ip()`). Behind a reverse proxy or a load balancer that is the
     * proxy's address until its address is declared in TRUSTED_PROXIES
     * (bootstrap/app.php, comma separated addresses / CIDR ranges, `*` only when
     * the application is reachable through the proxy alone): without it an
     * allowlist is either never satisfied or compared with the wrong address.
     * Never trust a proxy you do not run: a client could forge X-Forwarded-For.
     */

    /** Seconds between two writes of last_used_at for the same token and address. */
    'touch_every' => 60,
];
