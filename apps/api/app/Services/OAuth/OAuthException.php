<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use RuntimeException;

/**
 * An OAuth protocol error (RFC 6749 section 5.2 / 4.1.2.1). `redirectable`:
 * the redirect_uri was validated, so the error may travel back to the client
 * in the redirection; otherwise it is only shown to the user.
 */
class OAuthException extends RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $description = '',
        public readonly int $status = 400,
        public readonly bool $redirectable = false,
    ) {
        parent::__construct($description !== '' ? $description : $error);
    }
}
