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

    /**
     * ISO date of the end of the ban, for the `banned` reason.
     */
    public ?string $bannedUntil = null;

    /**
     * @param  array{message: string, code: string, banned_until: string|null}  $refusal  AccountBan::refusal()
     */
    public static function banned(array $refusal): self
    {
        $exception = new self($refusal['message'], 'banned');
        $exception->bannedUntil = $refusal['banned_until'];

        return $exception;
    }
}
