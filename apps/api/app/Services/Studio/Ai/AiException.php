<?php

declare(strict_types=1);

namespace App\Services\Studio\Ai;

use RuntimeException;
use Throwable;

/**
 * A refusal of the assistant, as a short code and the HTTP status to answer.
 * The message never carries what the provider said: an error body can echo
 * a part of the API key.
 */
class AiException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $details  validation messages of a proposal that was refused
     */
    public function __construct(
        public readonly string $reason,
        public readonly int $status = 502,
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($reason, 0, $previous);
    }
}
