<?php

declare(strict_types=1);

namespace App\Services\AuthHooks;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * What the caller of the API sees when a hook stops a request: either the
 * hook said no (`hook_rejected`, with the message it gave), or it failed and
 * is configured to refuse then (`hook_failed`, with a fixed message). Never
 * a trace, never what the hook answered beyond that message.
 */
class AuthHookRefused extends RuntimeException
{
    public function __construct(
        public readonly string $hook,
        public readonly string $error,
        string $message,
        public readonly int $status,
    ) {
        parent::__construct($message);
    }

    public static function rejected(string $hook, ?string $message, ?int $status = null): self
    {
        $message = trim((string) $message);

        return new self(
            $hook,
            'hook_rejected',
            $message !== '' ? mb_substr($message, 0, 300) : (string) __('auth.hook_rejected'),
            $status !== null && $status >= 400 && $status <= 499 ? $status : 403,
        );
    }

    public static function failed(string $hook): self
    {
        return new self($hook, 'hook_failed', (string) __('auth.hook_failed'), 503);
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage(), 'error' => $this->error, 'hook' => $this->hook], $this->status);
    }

    /** Refusals are an expected outcome: the failure itself was logged where it happened. */
    public function report(): bool
    {
        return true;
    }
}
