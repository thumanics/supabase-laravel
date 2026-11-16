<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema\Scalars;

/**
 * A date and time (timestamp, timestamptz), ISO 8601.
 */
class Datetime extends TextScalar
{
    public ?string $description = 'A date and time (timestamp, timestamptz), ISO 8601.';
}
