<?php

/*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */
/*
| Production origins come from CORS_ALLOWED_ORIGINS (comma-separated). An empty
| value (what docker compose passes for an unset `${VAR}`) falls back to
| APP_URL_FRONTEND, then to the default, instead of allowing no origin at all
| (which blocked every browser call). Trailing slashes are dropped: browsers
| send the Origin header without one, and the match is exact.
*/
$corsOrigins = static function (string $default): array {
    $configured = trim((string) env('CORS_ALLOWED_ORIGINS', ''));
    if ($configured === '') {
        $configured = trim((string) env('APP_URL_FRONTEND', '')) ?: $default;
    }

    return array_values(array_filter(array_map(
        static fn (string $origin): string => rtrim(trim($origin), '/'),
        explode(',', $configured)
    )));
};

if (config('app.env') === 'production') {
    return [
        'paths' => ['api/*', 'rest/*', 'broadcasting/auth', 'documents/*'],
        'allowed_methods' => ['*'],
        'allowed_origins' => $corsOrigins('http://localhost:4200'),
        'allowed_origins_patterns' => [],
        'allowed_headers' => ['*'],
        // Data API: row count of `Prefer: count=exact` (supabase-js / DataClient).
        'exposed_headers' => ['Content-Range'],
        'max_age' => 0,
        'supports_credentials' => true,
    ];
}

return [
    'paths' => ['api/*', 'rest/*', 'broadcasting/auth', 'documents/*', 'storage/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => ['http://localhost:4200', 'http://127.0.0.1:4200', 'http://192.168.1.13'],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    // Data API: row count of `Prefer: count=exact` (supabase-js / DataClient).
    'exposed_headers' => ['Content-Range'],
    'max_age' => 86400,
    'supports_credentials' => true,
];
