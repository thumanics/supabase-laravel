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
    private bool $dimensionMismatch = false;

    public static function provider(string $driver, string $reason): self
    {
        return new self("Embedding provider [{$driver}]: {$reason}");
    }

    public static function dimensions(string $table, string $column, int $expected, int $actual): self
    {
        $exception = new self("{$table}.{$column} expects {$expected} dimensions, the provider returned {$actual}.");
        $exception->dimensionMismatch = true;

        return $exception;
    }

    /**
     * A configuration error (column dimension vs. model), not a transient
     * failure: retrying the same call cannot succeed.
     */
    public function isDimensionMismatch(): bool
    {
        return $this->dimensionMismatch;
    }
}
