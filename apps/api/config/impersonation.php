<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Studio > Voir en tant que
    |--------------------------------------------------------------------------
    | An administrator views the application as an account, with its rights.
    | `notify_user`: the account gets an in-app notification once the session
    | has ended (platform setting `impersonation_notify_user`, group `security`).
    */
    'default_minutes' => 15,
    'max_minutes' => 60,
    'notify_user' => true,
];
