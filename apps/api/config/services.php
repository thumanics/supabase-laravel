<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | OAuth providers of the auth package (Authentication screen of the Studio):
    | a provider is "configured" once its {NAME}_CLIENT_ID is set; without a
    | client id the entry is ignored.
    */
    ...array_map(
        static fn (string $prefix): array => [
            'client_id' => env("{$prefix}_CLIENT_ID"),
            'client_secret' => env("{$prefix}_CLIENT_SECRET"),
            'redirect' => env("{$prefix}_REDIRECT_URI"),
        ],
        [
            'google' => 'GOOGLE',
            'github' => 'GITHUB',
            'gitlab' => 'GITLAB',
            'facebook' => 'FACEBOOK',
            'microsoft' => 'MICROSOFT',
            'apple' => 'APPLE',
            'linkedin' => 'LINKEDIN',
        ],
    ),

    'admin' => [
        // No defaults on purpose: the production seeder refuses to run without them,
        // so no deployment ends up with a guessable admin identity.
        'email' => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],

];
