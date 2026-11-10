<?php

namespace SupabaseLaravel\Auth\Exceptions;

use RuntimeException;

class InvalidRefreshToken extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function unknown(): self
    {
        return new self('Invalid refresh token.', 'invalid');
    }

    public static function expired(): self
    {
        return new self('Refresh token expired.', 'expired');
    }

    public static function reused(): self
    {
        return new self('Refresh token already used: session revoked.', 'reused');
    }

    public static function sessionEnded(): self
    {
        return new self('Session ended.', 'session_ended');
    }

    public static function banned(): self
    {
        return new self('This account is banned.', 'banned');
    }
}
