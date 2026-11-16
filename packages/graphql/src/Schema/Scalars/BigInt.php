<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema\Scalars;

/**
 * A 64-bit integer (bigint), as a string.
 */
class BigInt extends TextScalar
{
    public ?string $description = 'A 64-bit integer (bigint), as a string.';

    protected function pattern(): string
    {
        return '/^-?[0-9]{1,19}$/';
    }

    protected function acceptsNumbers(): bool
    {
        return true;
    }
}
