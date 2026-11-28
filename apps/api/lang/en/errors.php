<?php

declare(strict_types=1);

return [
    // What a client reads when the server failed (a database error, an
    // uncaught exception): never the technical text, which stays in the logs.
    'server' => 'An internal error occurred. Try again in a moment; if it persists, tell an administrator.',
];
