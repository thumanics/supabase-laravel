<?php

declare(strict_types=1);

namespace App\Services\Studio\Schema;

use RuntimeException;

/**
 * A change the schema designer refuses: the message is shown to the
 * administrator, the status is the HTTP answer (403, 404 or 422).
 */
final class SchemaDesignerException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
