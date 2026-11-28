<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Exceptions;

use RuntimeException;

/**
 * Refusal of an /auth/v1/admin/users or /admin/generate_link request:
 * `reason` is the code of the answer (GoTrue `error_code` as well).
 */
class AdminUserException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function emailExists(): self
    {
        return new self('A user with this email address has already been registered.', 'email_exists', 422);
    }

    public static function phoneExists(): self
    {
        return new self('A user with this phone number has already been registered.', 'phone_exists', 422);
    }

    public static function userNotFound(): self
    {
        return new self('User not found.', 'user_not_found', 404);
    }

    public static function unsupported(string $message): self
    {
        return new self($message, 'not_implemented', 501);
    }
}
