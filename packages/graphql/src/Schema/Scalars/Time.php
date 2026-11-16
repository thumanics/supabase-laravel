<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema\Scalars;

/**
 * A time of day (time, timetz).
 */
class Time extends TextScalar
{
    public ?string $description = 'A time of day (time, timetz).';
}
