<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Error of the administration API, rendered as the one error shape of the
 * platform: a machine code, a message, and per-field details when there are.
 *
 * @phpstan-type Details array<string, list<string>>
 */
class CronException extends RuntimeException
{
    /**
     * @param  Details  $details
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function forbidden(string $message = 'Only administrators can manage the scheduled jobs'): self
    {
        return new self(403, 'forbidden', $message);
    }

    public static function notFound(string $message = 'Scheduled job not found'): self
    {
        return new self(404, 'not_found', $message);
    }

    public static function notAllowed(string $type, string $target): self
    {
        return new self(422, 'not_allowed', "The {$type} \"{$target}\" is not in the cron allow list", [
            'target' => ["The {$type} \"{$target}\" is not in the cron allow list"],
        ]);
    }

    public static function disabled(): self
    {
        return new self(409, 'disabled', 'The scheduled jobs are disabled (CRON_ENABLED)');
    }

    public function render(): JsonResponse
    {
        $body = ['error' => $this->errorCode, 'message' => $this->getMessage()];

        if ($this->details !== []) {
            $body['errors'] = $this->details;
        }

        return response()->json($body, $this->status);
    }
}
