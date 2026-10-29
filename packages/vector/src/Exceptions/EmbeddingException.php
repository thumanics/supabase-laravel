<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Exceptions;

use RuntimeException;

/**
 * An embedding provider failed (network, HTTP status, malformed answer) or
 * answered with vectors that do not fit the column.
 */
class EmbeddingException extends RuntimeException
{
    public static function provider(string $driver, string $reason): self
    {
        return new self("Embedding provider [{$driver}]: {$reason}");
    }

    public static function dimensions(string $table, string $column, int $expected, int $actual): self
    {
        return new self("{$table}.{$column} expects {$expected} dimensions, the provider returned {$actual}.");
    }
}
