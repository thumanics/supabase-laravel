<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Broadcaster
    |--------------------------------------------------------------------------
    |
    | This option controls the default broadcaster that will be used by the
    | framework when an event needs to be broadcast. You may set this to
    | any of the connections defined in the "connections" array below.
    |
    | Supported: "reverb", "pusher", "ably", "redis", "log", "null"
    |
    */

    'default' => env('BROADCAST_CONNECTION', 'null'),

    /*
    |--------------------------------------------------------------------------
    | Broadcast Connections
    |--------------------------------------------------------------------------
    |
    | Here you may define all of the broadcast connections that will be used
    | to broadcast events to other systems or over WebSockets. Samples of
    | each available type of connection are provided inside this array.
    |
    */

    'connections' => [
        'pusher' => [
            'driver' => 'pusher',
            'key' => env('PUSHER_APP_KEY'),
            'secret' => env('PUSHER_APP_SECRET'),
            'app_id' => env('PUSHER_APP_ID'),
            'options' => [
                'cluster' => env('PUSHER_APP_CLUSTER'),
                'host' => env('PUSHER_HOST') ?: 'api-'.env('PUSHER_APP_CLUSTER', 'mt1').'.pusher.com',
                'port' => env('PUSHER_PORT', 443),
                'scheme' => env('PUSHER_SCHEME', 'https'),
                'encrypted' => true,
                'useTLS' => env('PUSHER_SCHEME', 'https') === 'https',
                // The former verify_peer/verify_peer_name entries were ignored by
                // pusher-php-server 7, which sends through the Guzzle client
                // configured below: TLS verification is set there, explicitly.
                'timeout' => 60,
            ],
            'client_options' => [
                // Guzzle client options: https://docs.guzzlephp.org/en/stable/request-options.html
                // TLS certificate verification of the Soketi/Pusher server stays
                // ON: channel authorisations and broadcast payloads travel on
                // this connection. Only a Soketi behind a self-signed certificate
                // needs PUSHER_VERIFY_TLS=false (plain http is not affected).
                'verify' => (bool) env('PUSHER_VERIFY_TLS', true),
            ],
        ],

        'ably' => [
            'driver' => 'ably',
            'key' => env('ABLY_KEY'),
        ],

        'log' => [
            'driver' => 'log',
        ],

        // Supabase Realtime (Phoenix): App\Broadcasting\PhoenixBroadcaster,
        // settings in config/chat.php `phoenix` (CHAT_PHOENIX_*).
        'phoenix' => [
            'driver' => 'phoenix',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
