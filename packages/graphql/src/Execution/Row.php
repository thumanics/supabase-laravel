<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Execution;

use ArrayAccess;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One row of a result. Fields are read from `$attributes`, the row exactly
 * as the Data API represents it (the table's API resource: hidden columns
 * are absent); the model is only used to follow relations.
 *
 * @implements ArrayAccess<string, mixed>
 */
final class Row implements ArrayAccess
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public readonly Model $model,
        public readonly array $attributes,
    ) {}

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->attributes[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->attributes[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('A row is read-only.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('A row is read-only.');
    }
}
