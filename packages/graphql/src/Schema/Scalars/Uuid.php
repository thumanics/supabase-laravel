<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema\Scalars;

/**
 * A universally unique identifier (uuid).
 */
class Uuid extends TextScalar
{
    public ?string $description = 'A universally unique identifier (uuid).';

    public string $name = 'UUID';

    protected function pattern(): string
    {
        return '/^[0-9a-fA-F]{8}-?(?:[0-9a-fA-F]{4}-?){3}[0-9a-fA-F]{12}$/';
    }
}
