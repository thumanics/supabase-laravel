<?php

declare(strict_types=1);

return [
    // What a client reads when the server failed (a database error, an
    // uncaught exception): never the technical text, which stays in the logs.
    'server' => 'Une erreur interne est survenue. Réessayez dans un instant ; si elle persiste, prévenez un administrateur.',
];
