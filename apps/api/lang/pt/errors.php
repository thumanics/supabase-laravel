<?php

declare(strict_types=1);

return [
    // What a client reads when the server failed (a database error, an
    // uncaught exception): never the technical text, which stays in the logs.
    'server' => 'Ocorreu um erro interno. Tente novamente dentro de momentos; se persistir, avise um administrador.',
];
