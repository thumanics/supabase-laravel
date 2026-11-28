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

    /** `fts(english)`: an operator and its text search configuration. */
    private const OPERATOR = '/^([a-z]+)(?:\(([^()]*)\))?$/';

    public function parse(string $queryString): RestQuery
    {
        $select = [new SelectField('*')];
        $filters = [];
        $order = [];
        $limit = null;
        $offset = null;
        $onConflict = null;
        $columns = null;
        $embedded = [];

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
                    if (str_contains($key, '.')) {
                        $this->parseEmbeddedParameter($embedded, $key, $value);
                        break;
                    }
                    $filters[] = $this->parseFilterParameter($key, $value);
            }
        }

        return new RestQuery($select, new LogicGroup('and', $filters), $order, $limit, $offset, $onConflict, $columns, array_map(
            fn (array $modifiers): EmbedModifiers => new EmbedModifiers($modifiers['filters'], $modifiers['order'], $modifiers['limit']),
            $embedded,
        ));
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

        if (str_contains($body, '::') || str_contains($body, '->')) {
            throw RestException::unsupported('Casts and JSON paths in select ("'.$item.'")');
        }

        // `name!hint!inner`: the relation to follow and the join type.
        $inner = false;
        $hint = null;
        if (str_contains($body, '!')) {
            $modifiers = explode('!', $body);
            $body = (string) array_shift($modifiers);
            if ($children === null) {
                throw RestException::parse('"failed to parse select parameter ('.$item.')"', '"!" only applies to an embedded resource');
            }
            foreach ($modifiers as $modifier) {
                if ($modifier === 'inner') {
                    $inner = true;
                } elseif ($modifier === 'left') {
                    $inner = false;
                } elseif ($hint === null) {
                    $this->assertIdentifier($modifier, 'select');
                    $hint = $modifier;
                } else {
                    throw RestException::parse('"failed to parse select parameter ('.$item.')"', 'unexpected "!'.$modifier.'"');
                }
            }
        }

        $this->assertIdentifier($body, 'select');
        if ($alias !== null) {
            $this->assertIdentifier($alias, 'select');
        }

        return new SelectField($body, $alias, $children, $inner, $hint);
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
        $this->assertIdentifier($key, 'filter');

        return $this->parseFilterExpression($key, $value);
    }

    /**
     * `posts.title=eq.x`, `posts.or=(...)`, `posts.order=id.desc`,
     * `posts.limit=3`: the last segment is the column or the modifier, the
     * others the path of the embedded resource as `select=` names it.
     *
     * @param  array<string, array{filters: list<Condition|LogicGroup>, order: list<OrderTerm>, limit: ?int}>  $embedded
     */
    private function parseEmbeddedParameter(array &$embedded, string $key, string $value): void
    {
        $segments = explode('.', $key);
        $last = (string) array_pop($segments);

        $negated = false;
        if (in_array($last, ['or', 'and'], true) && end($segments) === 'not') {
            array_pop($segments);
            $negated = true;
        }
        if ($segments === []) {
            throw RestException::parse('"failed to parse filter ('.$key.')"', 'expected a column or relation name');
        }
        foreach ($segments as $segment) {
            $this->assertIdentifier($segment, 'filter');
        }

        $path = implode('.', $segments);
        $embedded[$path] ??= ['filters' => [], 'order' => [], 'limit' => null];

        switch ($last) {
            case 'select':
            case 'offset':
                throw RestException::unsupported('The "'.$last.'" modifier on an embedded resource ("'.$key.'")');
            case 'order':
                array_push($embedded[$path]['order'], ...$this->parseOrder($value));
                break;
            case 'limit':
                $embedded[$path]['limit'] = $this->parseNonNegativeInteger($key, $value);
                break;
            case 'or':
            case 'and':
                $embedded[$path]['filters'][] = $this->parseLogicGroup(($negated ? 'not.' : '').$last, $value);
                break;
            default:
                $embedded[$path]['filters'][] = $this->parseFilterParameter($last, $value);
        }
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

        $config = null;
        if (preg_match(self::OPERATOR, $operator, $match) === 1 && isset($match[2])) {
            if (! in_array($match[1], Condition::TEXT_SEARCH, true)) {
                throw RestException::unsupported('The "'.$operator.'" filter operator');
            }
            // The configuration is bound, never interpolated; the pattern
            // only refuses early what cannot be a configuration name.
            if (preg_match(self::IDENTIFIER, $match[2]) !== 1) {
                throw RestException::parse('"failed to parse filter ('.$expression.')"', 'invalid text search configuration "'.$match[2].'"');
            }
            [$operator, $config] = [$match[1], $match[2]];
        }

        if (! in_array($operator, Condition::OPERATORS, true)) {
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

        return new Condition($column, $operator, $value, $negated, $config);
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
        foreach ($this->splitTopLevel($body, true) as $token) {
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
            if (! in_array($operator, Condition::OPERATORS, true) && preg_match(self::IDENTIFIER, $operator)) {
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
     * With `$braces`, the commas of an array or JSON literal (`cs.{a,b}`)
     * do not split either; a range literal (`[1,5)`) must be quoted.
     *
     * @return list<string>
     */
    public function splitTopLevel(string $value, bool $braces = false): array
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
            } elseif (! $inQuotes && $braces && $char === '{') {
                $depth++;
            } elseif (! $inQuotes && $braces && $char === '}') {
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
