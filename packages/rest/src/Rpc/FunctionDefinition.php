<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Rpc;

use InvalidArgumentException;

/**
 * One SQL function exposed at `/rest/v1/rpc/{name}`, as declared in
 * `rest.functions`. Everything that reaches the SQL of a call (schema,
 * name, argument names and types, column names) comes from here, that is
 * from the configuration, never from the request.
 */
final class FunctionDefinition
{
    public const VOLATILITIES = ['volatile', 'stable', 'immutable'];

    public const RETURNS = ['scalar', 'setof', 'void'];

    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** `integer`, `timestamp with time zone`, `numeric(10,2)`, `text[]`, `public.mood`. */
    private const TYPE = '/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?(?: [A-Za-z]+)*(?:\(\d+(?:,\d+)?\))?(?:\[\])*$/';

    /**
     * @param  array<string, string|null>  $arguments  argument name to SQL type (null: PostgreSQL infers it from the signature)
     * @param  list<string>  $optional  arguments the function gives a DEFAULT
     * @param  'volatile'|'stable'|'immutable'  $volatility
     * @param  'scalar'|'setof'|'void'  $returns
     * @param  list<string>  $columns  columns of the returned rows that `select=`, the filters and `order=` may name
     * @param  string|null  $schema  null: the default schema of `rest.schemas`
     * @param  bool  $roleSwitch  false: the function may run without a switched role (see FunctionCaller)
     */
    public function __construct(
        public readonly string $name,
        public readonly array $arguments = [],
        public readonly array $optional = [],
        public readonly string $volatility = 'volatile',
        public readonly string $returns = 'scalar',
        public readonly array $columns = [],
        public readonly bool $public = false,
        public readonly ?string $schema = null,
        public readonly bool $roleSwitch = true,
    ) {}

    /**
     * @param  array<int|string, mixed>  $entry
     * @param  list<string>  $schemas  `rest.schemas`
     */
    public static function fromConfig(string $name, array $entry, array $schemas): self
    {
        $fail = static fn (string $problem): InvalidArgumentException => new InvalidArgumentException("rest.functions.{$name}: {$problem}");

        if (preg_match(self::IDENTIFIER, $name) !== 1) {
            throw $fail('the name must be a plain identifier, without schema.');
        }

        $arguments = [];
        foreach ((array) ($entry['arguments'] ?? []) as $key => $value) {
            // ['a', 'b'] or ['a' => 'integer', 'b' => 'text[]'], mixed at will.
            [$argument, $type] = is_int($key) ? [$value, null] : [$key, $value];
            if (! is_string($argument) || preg_match(self::IDENTIFIER, $argument) !== 1) {
                throw $fail('an argument name must be a plain identifier.');
            }
            if ($type !== null && (! is_string($type) || preg_match(self::TYPE, $type) !== 1)) {
                throw $fail("the type of '{$argument}' is not a plain SQL type name.");
            }
            $arguments[$argument] = $type;
        }

        $optional = array_values((array) ($entry['optional'] ?? []));
        foreach ($optional as $argument) {
            if (! is_string($argument) || ! array_key_exists($argument, $arguments)) {
                throw $fail('`optional` names an argument that is not in `arguments`.');
            }
        }

        $columns = array_values((array) ($entry['columns'] ?? []));
        foreach ($columns as $column) {
            if (! is_string($column) || preg_match(self::IDENTIFIER, $column) !== 1) {
                throw $fail('a column name must be a plain identifier.');
            }
        }

        $volatility = $entry['volatility'] ?? 'volatile';
        if (! in_array($volatility, self::VOLATILITIES, true)) {
            throw $fail('`volatility` is one of '.implode(', ', self::VOLATILITIES).'.');
        }

        $returns = $entry['returns'] ?? 'scalar';
        if (! in_array($returns, self::RETURNS, true)) {
            throw $fail('`returns` is one of '.implode(', ', self::RETURNS).'.');
        }

        $schema = $entry['schema'] ?? null;
        if ($schema !== null && (! is_string($schema) || ! in_array($schema, $schemas, true))) {
            throw $fail('`schema` must be one of rest.schemas ('.implode(', ', $schemas).').');
        }

        return new self(
            name: $name,
            arguments: $arguments,
            optional: $optional,
            volatility: $volatility,
            returns: $returns,
            columns: $columns,
            public: (bool) ($entry['public'] ?? false),
            schema: $schema,
            roleSwitch: (bool) ($entry['role_switch'] ?? true),
        );
    }

    /**
     * GET and HEAD only reach a function that does not write.
     */
    public function isReadOnly(): bool
    {
        return $this->volatility !== 'volatile';
    }

    /**
     * @return list<string>
     */
    public function required(): array
    {
        return array_values(array_diff(array_keys($this->arguments), $this->optional));
    }
}
