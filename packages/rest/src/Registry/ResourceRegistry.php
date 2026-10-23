<?php

namespace SupabaseLaravel\Rest\Registry;

/**
 * The tables exposed by the Data API. Anything not registered here does not
 * exist for /rest/v1 (exposure is opt-in, like PostgREST since 2026).
 */
class ResourceRegistry
{
    /** @var array<string, ResourceDefinition> */
    private array $definitions = [];

    /**
     * @param  array<string, class-string|array<string, mixed>>  $resources
     */
    public function __construct(array $resources)
    {
        foreach ($resources as $table => $entry) {
            $this->definitions[$table] = ResourceDefinition::fromConfig($table, $entry);
        }
    }

    public function find(string $table): ?ResourceDefinition
    {
        return $this->definitions[$table] ?? null;
    }

    /**
     * @return list<ResourceDefinition>
     */
    public function all(): array
    {
        return array_values($this->definitions);
    }

    /**
     * @return list<string>
     */
    public function publicTables(): array
    {
        return array_values(array_map(
            fn (ResourceDefinition $definition): string => $definition->table,
            array_filter($this->definitions, fn (ResourceDefinition $definition): bool => $definition->public),
        ));
    }

    /**
     * The registered table serving the given model class (exact class first,
     * then a parent/child class, e.g. spatie Role vs App\Models\Roles).
     */
    public function findByModel(string $modelClass): ?ResourceDefinition
    {
        $related = null;
        foreach ($this->definitions as $definition) {
            $registered = $definition->modelClass();
            if ($registered === null) {
                continue;
            }
            if ($registered === $modelClass) {
                return $definition;
            }
            if ($related === null && (is_a($registered, $modelClass, true) || is_a($modelClass, $registered, true))) {
                $related = $definition;
            }
        }

        return $related;
    }
}
