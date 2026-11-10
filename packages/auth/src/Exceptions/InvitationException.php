<?php

namespace SupabaseLaravel\Auth\Exceptions;

use RuntimeException;

class InvitationException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function alreadyRegistered(): self
    {
        return new self('This address already belongs to an account.', 'already_registered', 422);
    }
}
