<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Rpc;

use InvalidArgumentException;

/**
 * The SQL functions exposed by the Data API (`rest.functions`). Like the
 * tables, exposure is opt-in: a function that is not declared here does
 * not exist for /rest/v1/rpc, whatever the database holds (PGRST202).
 */
class FunctionRegistry
{
    /** @var array<string, FunctionDefinition> */
    private array $definitions = [];

    /**
     * @param  array<int|string, mixed>  $functions
     * @param  list<string>  $schemas
     */
    public function __construct(array $functions, array $schemas)
    {
        foreach ($functions as $name => $entry) {
            if (! is_string($name) || ! is_array($entry)) {
                throw new InvalidArgumentException('rest.functions: each entry is `name => [options]`.');
            }
            $this->definitions[$name] = FunctionDefinition::fromConfig($name, $entry, $schemas);
        }
    }

    public function find(string $name): ?FunctionDefinition
    {
        return $this->definitions[$name] ?? null;
    }

    /**
     * Every declared function, in declaration order.
     *
     * @return list<FunctionDefinition>
     */
    public function all(): array
    {
        return array_values($this->definitions);
    }

    /**
     * Functions reachable without an account (the role is then `anon`).
     *
     * @return list<string>
     */
    public function publicNames(): array
    {
        return array_values(array_map(
            static fn (FunctionDefinition $definition): string => $definition->name,
            array_filter($this->definitions, static fn (FunctionDefinition $definition): bool => $definition->public),
        ));
    }
}
