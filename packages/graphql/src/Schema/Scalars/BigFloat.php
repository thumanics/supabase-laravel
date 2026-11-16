<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema\Scalars;

/**
 * An arbitrary precision number (numeric), as a string.
 */
class BigFloat extends TextScalar
{
    public ?string $description = 'An arbitrary precision number (numeric), as a string.';

    protected function pattern(): string
    {
        return '/^-?(?:[0-9]+(?:[.][0-9]*)?|[.][0-9]+)(?:[eE][-+]?[0-9]+)?$|^-?Infinity$|^NaN$/';
    }

    protected function acceptsNumbers(): bool
    {
        return true;
    }
}
