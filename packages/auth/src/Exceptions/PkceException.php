<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Exceptions;

use RuntimeException;

/**
 * A PKCE exchange that cannot give a session: `errorCode` and `status` are
 * those GoTrue answers (flow_state_not_found, flow_state_expired,
 * bad_code_verifier).
 */
class PkceException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
    ) {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self('flow_state_not_found', 'invalid flow state, no valid flow state found', 404);
    }

    public static function expired(): self
    {
        return new self('flow_state_expired', 'invalid flow state, flow state has expired', 422);
    }

    public static function badVerifier(): self
    {
        return new self('bad_code_verifier', 'code challenge does not match previously saved code verifier', 400);
    }
}
