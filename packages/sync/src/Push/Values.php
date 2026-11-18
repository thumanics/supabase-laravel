<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use Stringable;

/**
 * Whether two values of a column are the same value, whatever way each side
 * spells it: the client sends JSON (`"5"`, `5`, `true`), the model hands back
 * what its casts make of the column (an int, a Carbon date, an array).
 */
final class Values
{
    /**
     * @param  string  $kind  the kind of the column (`PushTables::kind`): a `text` column
     *                        is compared as the exact string it holds ("True" is not "true",
     *                        "1.0" is not "1"); the other kinds are compared by value
     */
    public static function same(mixed $a, mixed $b, string $kind = 'other'): bool
    {
        if ($kind === 'text') {
            return self::text($a) === self::text($b);
        }

        return self::normal($a) === self::normal($b);
    }

    /** Null, or the exact string; anything that is not a plain scalar is never equal to a string. */
    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof Stringable) {
            return (string) $value;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return "\0".get_debug_type($value);
    }

    private static function normal(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return 'd:'.$value->getTimestamp().'.'.$value->format('u');
        }
        if ($value instanceof Stringable) {
            $value = (string) $value;
        }
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return 'n:'.($value ? '1' : '0');
        }
        if (is_int($value) || is_float($value)) {
            return 'n:'.self::number((string) $value);
        }
        if (is_string($value)) {
            if (is_numeric($value) && preg_match('/^-?\d+(\.\d+)?$/', $value) === 1) {
                return 'n:'.self::number($value);
            }
            if (in_array(strtolower($value), ['true', 'false'], true)) {
                return 'n:'.(strtolower($value) === 'true' ? '1' : '0');
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value) === 1) {
                try {
                    return self::normal(new DateTimeImmutable($value));
                } catch (Exception) {
                    // Not a date after all: compared as text.
                }
            }

            return 's:'.$value;
        }
        if (is_array($value)) {
            return 'j:'.json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE);
        }

        return 'o:'.get_debug_type($value);
    }

    private static function number(string $value): string
    {
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return $value === '' || $value === '-0' ? '0' : $value;
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? self::sorted($item) : $item, $value);
    }
}
