<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * Validation of the arguments of the tools, and the PostgREST query string
 * they translate to. Identifiers are checked against a strict pattern and
 * every value is percent-encoded: nothing the assistant sends is ever
 * concatenated into SQL (the Data API parses and binds it).
 */
final class Arguments
{
    public const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/';

    public const OPERATORS = ['eq', 'neq', 'lt', 'gt', 'like', 'in'];

    /**
     * @param  array<string, mixed>  $arguments
     */
    public static function identifier(array $arguments, string $key): string
    {
        $value = $arguments[$key] ?? null;

        if (! is_string($value) || preg_match(self::IDENTIFIER, $value) !== 1) {
            throw new McpInvalidParams("\"{$key}\" must be a name made of letters, digits and underscores.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public static function bucket(array $arguments, string $key = 'bucket'): string
    {
        $value = $arguments[$key] ?? null;

        if (! is_string($value) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $value) !== 1) {
            throw new McpInvalidParams("\"{$key}\" must be a bucket name.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public static function integer(array $arguments, string $key, int $default, int $min, int $max): int
    {
        if (! array_key_exists($key, $arguments) || $arguments[$key] === null) {
            return $default;
        }

        $value = $arguments[$key];
        if (! is_int($value) || $value < $min || $value > $max) {
            throw new McpInvalidParams("\"{$key}\" must be an integer between {$min} and {$max}.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    public static function columns(array $arguments, string $key = 'columns'): array
    {
        $columns = $arguments[$key] ?? [];
        if (! is_array($columns) || ! array_is_list($columns) || count($columns) > 100) {
            throw new McpInvalidParams("\"{$key}\" must be a list of at most 100 column names.");
        }

        foreach ($columns as $column) {
            if (! is_string($column) || preg_match(self::IDENTIFIER, $column) !== 1) {
                throw new McpInvalidParams("\"{$key}\" must only hold column names.");
            }
        }

        return array_values(array_unique($columns));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<array{0: string, 1: string, 2: string}> column, operator, PostgREST expression
     */
    public static function filters(array $arguments, bool $required): array
    {
        $filters = $arguments['filters'] ?? [];
        if (! is_array($filters) || ($filters !== [] && ! array_is_list($filters)) || count($filters) > 20) {
            throw new McpInvalidParams('"filters" must be a list of at most 20 filters.');
        }

        if ($required && $filters === []) {
            throw new McpInvalidParams('"filters" is required: this tool never touches every row of a table.');
        }

        $out = [];
        foreach ($filters as $filter) {
            if (! is_array($filter) || ! is_string($filter['column'] ?? null) || preg_match(self::IDENTIFIER, $filter['column']) !== 1) {
                throw new McpInvalidParams('Each filter needs a "column" name.');
            }

            $operator = $filter['op'] ?? 'eq';
            if (! is_string($operator) || ! in_array($operator, self::OPERATORS, true)) {
                throw new McpInvalidParams('The filter operator must be one of: '.implode(', ', self::OPERATORS).'.');
            }

            $value = $filter['value'] ?? null;
            if ($operator === 'in') {
                if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > 100) {
                    throw new McpInvalidParams('The "in" operator takes a list of 1 to 100 values.');
                }
                $items = array_map(static fn (mixed $item): string => '"'.addcslashes(self::scalar($item), '"'.chr(92)).'"', $value);
                $out[] = [$filter['column'], $operator, 'in.('.implode(',', $items).')'];

                continue;
            }

            $out[] = [$filter['column'], $operator, $operator.'.'.self::scalar($value)];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<string> `column.asc` terms
     */
    public static function order(array $arguments): array
    {
        $order = $arguments['order'] ?? [];
        if (! is_array($order) || ! array_is_list($order) || count($order) > 5) {
            throw new McpInvalidParams('"order" must be a list of at most 5 terms.');
        }

        $terms = [];
        foreach ($order as $term) {
            if (! is_array($term) || ! is_string($term['column'] ?? null) || preg_match(self::IDENTIFIER, $term['column']) !== 1) {
                throw new McpInvalidParams('Each order term needs a "column" and an optional "direction" (asc or desc).');
            }
            $direction = strtolower((string) ($term['direction'] ?? 'asc'));
            if (! in_array($direction, ['asc', 'desc'], true)) {
                throw new McpInvalidParams('The order direction must be asc or desc.');
            }
            $terms[] = $term['column'].'.'.$direction;
        }

        return $terms;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $filters
     * @param  array<string, string>  $extra  more query parameters
     */
    public static function queryString(array $filters, array $extra = []): string
    {
        $pairs = [];
        foreach ($extra as $key => $value) {
            $pairs[] = rawurlencode($key).'='.rawurlencode($value);
        }
        foreach ($filters as [$column, , $expression]) {
            $pairs[] = rawurlencode($column).'='.rawurlencode($expression);
        }

        return implode('&', $pairs);
    }

    private static function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_string($value) && mb_strlen($value) <= 1000) {
            return $value;
        }

        throw new McpInvalidParams('A filter value must be a string (1000 characters at most), a number or a boolean.');
    }
}
