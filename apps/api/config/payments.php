<?php

/*
|--------------------------------------------------------------------------
| Mobile money payments (Wave, Orange Money, MTN MoMo)
|--------------------------------------------------------------------------
|
| Defaults read from the .env; every value but the fixed provider endpoints
| can be changed from Studio > Configuration > Paiements (PlatformSettings,
| group `payments`, secrets encrypted and write-only). The endpoints of each
| provider are fixed per mode in App\Services\Payments\Gateways: none is
| editable, so an administrator cannot make the server call another host.
|
| `mode` is `test` (sandbox, the default) or `production`.
|
| Limits are in MAJOR units of the currency (1000 = 1000 XOF, 10 = 10 GHS);
| 0 means no limit. `ttl_minutes`: age at which a payment still pending is
| expired. `create_per_hour`: payments one user may start per hour.
|
*/

return [

    'enabled_providers' => env('PAYMENTS_PROVIDERS', 'wave,orange_money,mtn_momo'),

    'ttl_minutes' => (int) env('PAYMENTS_TTL_MINUTES', 30),

    'create_per_hour' => (int) env('PAYMENTS_CREATE_PER_HOUR', 30),

    // Where the payer comes back after the provider page. Never trusted: only a
    // verified webhook or a status query moves a payment to succeeded.
    'return_url' => env('PAYMENTS_RETURN_URL'),

    'metadata_max_bytes' => 2048,

    'wave' => [
        'mode' => env('PAYMENTS_WAVE_MODE', 'test'),
        'api_key' => env('PAYMENTS_WAVE_API_KEY'),
        'webhook_secret' => env('PAYMENTS_WAVE_WEBHOOK_SECRET'),
        'min_amount' => (int) env('PAYMENTS_WAVE_MIN', 100),
        'max_amount' => (int) env('PAYMENTS_WAVE_MAX', 1000000),
    ],

    'orange_money' => [
        'mode' => env('PAYMENTS_ORANGE_MODE', 'test'),
        'client_id' => env('PAYMENTS_ORANGE_CLIENT_ID'),
        'client_secret' => env('PAYMENTS_ORANGE_CLIENT_SECRET'),
        'merchant_key' => env('PAYMENTS_ORANGE_MERCHANT_KEY'),
        'country' => env('PAYMENTS_ORANGE_COUNTRY', 'ci'),
        'min_amount' => (int) env('PAYMENTS_ORANGE_MIN', 100),
        'max_amount' => (int) env('PAYMENTS_ORANGE_MAX', 1000000),
    ],

    'mtn_momo' => [
        'mode' => env('PAYMENTS_MTN_MODE', 'test'),
        'subscription_key' => env('PAYMENTS_MTN_SUBSCRIPTION_KEY'),
        'api_user' => env('PAYMENTS_MTN_API_USER'),
        'api_key' => env('PAYMENTS_MTN_API_KEY'),
        'target_environment' => env('PAYMENTS_MTN_TARGET_ENVIRONMENT', 'mtnivorycoast'),
        'min_amount' => (int) env('PAYMENTS_MTN_MIN', 100),
        'max_amount' => (int) env('PAYMENTS_MTN_MAX', 1000000),
    ],

];
