<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Exceptions;

use RuntimeException;

/**
 * A single sign-on that cannot go on. `reason` is the code given to the
 * client and written to the audit log; `detail` is for the application log
 * only (it may quote what the provider answered).
 */
class SsoException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message = 'The single sign-on failed.',
        public readonly int $status = 400,
        public readonly ?string $detail = null,
    ) {
        parent::__construct($message);
    }
}
