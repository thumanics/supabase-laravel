<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema\Scalars;

/**
 * A calendar date (date), ISO 8601.
 */
class Date extends TextScalar
{
    public ?string $description = 'A calendar date (date), ISO 8601.';
}
