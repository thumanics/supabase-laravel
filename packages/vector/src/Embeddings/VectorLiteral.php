<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Embeddings;

use InvalidArgumentException;

/**
 * pgvector's text format: `[0.1,0.2,0.3]`.
 */
final class VectorLiteral
{
    /**
     * @param  list<float>  $vector
     */
    public static function encode(array $vector): string
    {
        return '['.implode(',', array_map(fn (float $value): string => self::number($value), $vector)).']';
    }

    /**
     * @return list<float>
     */
    public static function decode(string $literal): array
    {
        $decoded = json_decode($literal, true);

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new InvalidArgumentException("Not a vector literal: {$literal}");
        }

        return array_map(fn (mixed $value): float => is_int($value) || is_float($value) ? (float) $value : throw new InvalidArgumentException("Not a vector literal: {$literal}"), $decoded);
    }

    private static function number(float $value): string
    {
        if (! is_finite($value)) {
            throw new InvalidArgumentException('A vector component must be a finite number.');
        }

        return (string) json_encode($value);
    }
}
