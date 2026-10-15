<?php

namespace SupabaseLaravel\Auth\Exceptions;

use RuntimeException;

class MfaException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function invalidCode(): self
    {
        return new self('Invalid code.', 'invalid_code', 401);
    }

    public static function rejected(string $message): self
    {
        return new self($message, 'rejected', 403);
    }

    public static function challengeRequired(): self
    {
        return new self('A challenge is required for a verified factor.', 'challenge_required', 422);
    }

    public static function invalidChallenge(): self
    {
        return new self('The challenge does not belong to this factor.', 'invalid_challenge', 422);
    }

    public static function challengeExpired(): self
    {
        return new self('The challenge expired or has no attempts left.', 'challenge_expired', 422);
    }

    public static function unsupported(string $type): self
    {
        return new self("Factor type `{$type}` is not available.", 'unsupported_factor', 422);
    }
}
