<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Exceptions;

use GraphQL\Error\ClientAware;
use GraphQL\Error\ProvidesExtensions;
use RuntimeException;
use SupabaseLaravel\Rest\Exceptions\RestException;

/**
 * A Data API error as a GraphQL error: the message, and the PostgREST
 * `code`, `details` and `hint` (plus the HTTP status /rest/v1 would have
 * answered) under `extensions`. Safe to show: the Data API's translator
 * already replaced unexpected failures with "Internal server error".
 */
class GraphQLError extends RuntimeException implements ClientAware, ProvidesExtensions
{
    public function __construct(public readonly RestException $error)
    {
        parent::__construct($error->getMessage(), 0, $error);
    }

    public function isClientSafe(): bool
    {
        return true;
    }

    /**
     * @return array{code: string, status: int, details: ?string, hint: ?string}
     */
    public function getExtensions(): array
    {
        return [
            'code' => $this->error->errorCode,
            'status' => $this->error->status,
            'details' => $this->error->details,
            'hint' => $this->error->hint,
        ];
    }
}
