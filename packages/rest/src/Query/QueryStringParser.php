<?php

namespace SupabaseLaravel\Rest\Query;

use SupabaseLaravel\Rest\Exceptions\RestException;

/**
 * Parses the PostgREST query-string grammar used by supabase-js.
 *
 * Works on the RAW query string: PHP's own parsing drops repeated keys
 * (`age=gte.18&age=lte.65`) and turns dots in keys into underscores.
 */
class QueryStringParser
{
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    private const RESERVED_EMBED_PARAMS = ['select', 'order', 'limit', 'offset', 'or', 'and'];

    public function parse(string $queryString): RestQuery
    {
        $select = [new SelectField('*')];
        $filters = [];
        $order = [];
        $limit = null;
        $offset = null;
        $onConflict = null;
        $columns = null;

        foreach ($this->pairs($queryString) as [$key, $value]) {
            switch ($key) {
                case 'select':
                    $select = $this->parseSelect($value);
                    break;
                case 'order':
                    array_push($order, ...$this->parseOrder($value));
                    break;
                case 'limit':
                    $limit = $this->parseNonNegativeInteger('limit', $value);
                    break;
                case 'offset':
                    $offset = $this->parseNonNegativeInteger('offset', $value);
                    break;
                case 'on_conflict':
                    $onConflict = $this->parseColumnList('on_conflict', $value);
                    break;
                case 'columns':
                    $columns = $this->parseColumnList('columns', $value);
                    break;
                case 'or':
                case 'and':
                case 'not.or':
                case 'not.and':
                    $filters[] = $this->parseLogicGroup($key, $value);
                    break;
                default:
                    $filters[] = $this->parseFilterParameter($key, $value);
            }
        }

        return new RestQuery($select, new LogicGroup('and', $filters), $order, $limit, $offset, $onConflict, $columns);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function pairs(string $queryString): array
    {
        $pairs = [];
        foreach (explode('&', $queryString) as $part) {
            if ($part === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $pairs[] = [urldecode($key), urldecode($value)];
        }

        return $pairs;
    }

    /**
     * @return list<SelectField>
     */
    public function parseSelect(string $value): array
    {
        $value = $this->stripWhitespace($value);
        if ($value === '') {
            return [new SelectField('*')];
        }

        $fields = [];
        foreach ($this->splitTopLevel($value) as $item) {
            $fields[] = $this->parseSelectItem($item);
        }

        return $fields;
    }

    private function parseSelectItem(string $item): SelectField
    {
        if ($item === '*') {
            return new SelectField('*');
        }

        if (str_starts_with($item, '...')) {
            throw RestException::unsupported('Spreading an embedded resource ("...")');
        }

        $alias = null;
        $children = null;
        $body = $item;

        $parenthesis = strpos($body, '(');
        $colon = strpos($body, ':');
        if ($colon !== false && ($parenthesis === false || $colon < $parenthesis) && ! str_contains(substr($body, 0, $colon + 2), '::')) {
            $alias = substr($body, 0, $colon);
            $body = substr($body, $colon + 1);
            $parenthesis = strpos($body, '(');
        }

        if ($parenthesis !== false) {
            if (! str_ends_with($body, ')')) {
                throw RestException::parse('"failed to parse select parameter ('.$item.')"', 'unexpected end of embedded resource');
            }
            $inner = substr($body, $parenthesis + 1, -1);
            $body = substr($body, 0, $parenthesis);
            if ($inner === '') {
                throw RestException::unsupported('Aggregate functions ("'.$body.'()")');
            }
            $children = $this->parseSelect($inner);
        }

        if (str_contains($body, '!')) {
            throw RestException::unsupported('Embedding hints and !inner joins ("'.$item.'")', 'Embed by Eloquent relation name only.');
        }
        if (str_contains($body, '::') || str_contains($body, '->')) {
            throw RestException::unsupported('Casts and JSON paths in select ("'.$item.'")');
        }

        $this->assertIdentifier($body, 'select');
        if ($alias !== null) {
            $this->assertIdentifier($alias, 'select');
        }

        return new SelectField($body, $alias, $children);
    }

    /**
     * @return list<OrderTerm>
     */
    public function parseOrder(string $value): array
    {
        $terms = [];
        foreach ($this->splitTopLevel($this->stripWhitespace($value)) as $item) {
            if (str_contains($item, '(')) {
                throw RestException::unsupported('Ordering by an embedded resource ("'.$item.'")');
            }

            $segments = explode('.', $item);
            $column = array_shift($segments);
            $this->assertIdentifier($column, 'order');

            $direction = 'asc';
            $nulls = null;
            foreach ($segments as $segment) {
                match ($segment) {
                    'asc', 'desc' => $direction = $segment,
                    'nullsfirst' => $nulls = 'first',
                    'nullslast' => $nulls = 'last',
                    default => throw RestException::parse('"failed to parse order ('.$item.')"', 'unexpected "'.$segment.'"'),
                };
            }

            $terms[] = new OrderTerm($column, $direction, $nulls);
        }

        return $terms;
    }

    private function parseFilterParameter(string $key, string $value): Condition
    {
        if (str_contains($key, '.')) {
            $last = substr($key, strrpos($key, '.') + 1);

            throw in_array($last, self::RESERVED_EMBED_PARAMS, true)
                ? RestException::unsupported('Modifiers on embedded resources ("'.$key.'")')
                : RestException::unsupported('Filtering on embedded resources ("'.$key.'")', 'Filter on the columns of the requested table.');
        }

        $this->assertIdentifier($key, 'filter');

        return $this->parseFilterExpression($key, $value);
    }

    /**
     * Parses `[not.]operator.value` for the given column.
     */
    public function parseFilterExpression(string $column, string $expression, bool $quoted = false): Condition
    {
        $negated = false;
        if (str_starts_with($expression, 'not.')) {
            $negated = true;
            $expression = substr($expression, 4);
        }

        $dot = strpos($expression, '.');
        $operator = $dot === false ? $expression : substr($expression, 0, $dot);
        $raw = $dot === false ? null : substr($expression, $dot + 1);

        if (! in_array($operator, Condition::OPERATORS, true)) {
            if (preg_match('/^(\w+)\(/', $operator, $match) || in_array($operator, ['match', 'imatch', 'fts', 'plfts', 'phfts', 'wfts', 'cs', 'cd', 'ov', 'sl', 'sr', 'nxl', 'nxr', 'adj', 'isdistinct'], true)) {
                throw RestException::unsupported('The "'.($match[1] ?? $operator).'" filter operator');
            }

            throw RestException::parse('"failed to parse filter ('.$expression.')"', 'unknown operator "'.$operator.'"');
        }

        if ($raw === null) {
            throw RestException::parse('"failed to parse filter ('.$expression.')"', 'missing value');
        }

        $value = match ($operator) {
            'in' => $this->parseList($raw),
            'is' => $this->parseIsValue($raw),
            default => $quoted ? $this->unquote($raw) : $raw,
        };

        return new Condition($column, $operator, $value, $negated);
    }

    private function parseLogicGroup(string $key, string $value): LogicGroup
    {
        $negated = str_starts_with($key, 'not.');
        $type = $negated ? substr($key, 4) : $key;

        if (! str_starts_with($value, '(') || ! str_ends_with($value, ')')) {
            throw RestException::parse('"failed to parse logic tree ('.$value.')"', 'expected "(" and ")"');
        }

        return new LogicGroup($type, $this->parseLogicChildren(substr($value, 1, -1)), $negated);
    }

    /**
     * @return list<Condition|LogicGroup>
     */
    private function parseLogicChildren(string $body): array
    {
        $children = [];
        foreach ($this->splitTopLevel($body) as $token) {
            if (preg_match('/^(not\.)?(and|or)\((.*)\)$/s', $token, $match)) {
                $children[] = new LogicGroup($match[2], $this->parseLogicChildren($match[3]), $match[1] !== '');

                continue;
            }

            $dot = strpos($token, '.');
            if ($dot === false) {
                throw RestException::parse('"failed to parse logic tree ('.$body.')"', 'unexpected "'.$token.'"');
            }

            $column = substr($token, 0, $dot);
            $this->assertIdentifier($column, 'filter');

            $rest = substr($token, $dot + 1);
            $operator = explode('.', str_starts_with($rest, 'not.') ? substr($rest, 4) : $rest)[0];
            if (! in_array($operator, Condition::OPERATORS, true) && preg_match(self::IDENTIFIER, $operator)
                && ! in_array($operator, ['match', 'imatch', 'fts', 'plfts', 'phfts', 'wfts', 'cs', 'cd', 'ov', 'sl', 'sr', 'nxl', 'nxr', 'adj', 'isdistinct'], true)) {
                throw RestException::unsupported('Filtering on embedded resources ("'.$token.'")');
            }

            $children[] = $this->parseFilterExpression($column, $rest, true);
        }

        return $children;
    }

    /**
     * `(a,"b,c",null)` to a list; a bare `null` stands for SQL NULL.
     *
     * @return list<string|null>
     */
    private function parseList(string $raw): array
    {
        if (! str_starts_with($raw, '(') || ! str_ends_with($raw, ')')) {
            throw RestException::parse('"failed to parse filter (in.'.$raw.')"', 'expected a list like (a,b)');
        }

        $inner = substr($raw, 1, -1);
        if ($inner === '') {
            return [];
        }

        return array_map(
            fn (string $item): ?string => $item === 'null' ? null : $this->unquote($item),
            $this->splitTopLevel($inner),
        );
    }

    private function parseIsValue(string $raw): ?bool
    {
        return match (strtolower($raw)) {
            'null' => null,
            'true' => true,
            'false' => false,
            default => throw RestException::parse('"failed to parse filter (is.'.$raw.')"', 'is accepts null, true or false'),
        };
    }

    /**
     * @return list<string>
     */
    private function parseColumnList(string $parameter, string $value): array
    {
        $columns = array_map(fn (string $column): string => $this->unquote($column), $this->splitTopLevel($this->stripWhitespace($value)));
        foreach ($columns as $column) {
            $this->assertIdentifier($column, $parameter);
        }

        return $columns;
    }

    private function parseNonNegativeInteger(string $parameter, string $value): int
    {
        if (! preg_match('/^\d+$/', $value)) {
            throw RestException::parse('"failed to parse '.$parameter.' parameter ('.$value.')"', 'expected a non-negative integer');
        }

        return (int) $value;
    }

    /**
     * Splits on commas that are neither inside parentheses nor inside
     * double quotes (backslash escapes the next character inside quotes).
     *
     * @return list<string>
     */
    public function splitTopLevel(string $value): array
    {
        $items = [];
        $current = '';
        $depth = 0;
        $inQuotes = false;
        $length = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];

            if ($inQuotes && $char === '\\' && $i + 1 < $length) {
                $current .= $char.$value[++$i];

                continue;
            }
            if ($char === '"') {
                $inQuotes = ! $inQuotes;
            } elseif (! $inQuotes && $char === '(') {
                $depth++;
            } elseif (! $inQuotes && $char === ')') {
                $depth--;
            } elseif (! $inQuotes && $depth === 0 && $char === ',') {
                $items[] = $current;
                $current = '';

                continue;
            }
            $current .= $char;
        }

        if ($inQuotes || $depth !== 0) {
            throw RestException::parse('"failed to parse ('.$value.')"', 'unbalanced quotes or parentheses');
        }

        $items[] = $current;

        return $items;
    }

    private function unquote(string $value): string
    {
        if (strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
            return (string) preg_replace('/\\\\(.)/s', '$1', substr($value, 1, -1));
        }

        return $value;
    }

    /**
     * Removes whitespace outside double quotes.
     */
    private function stripWhitespace(string $value): string
    {
        $result = '';
        $inQuotes = false;
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if ($char === '"') {
                $inQuotes = ! $inQuotes;
            }
            if (! $inQuotes && ctype_space($char)) {
                continue;
            }
            $result .= $char;
        }

        return $result;
    }

    private function assertIdentifier(string $name, string $context): void
    {
        if (! preg_match(self::IDENTIFIER, $name)) {
            throw RestException::parse('"failed to parse '.$context.' ('.$name.')"', 'expected a column or relation name');
        }
    }
}
