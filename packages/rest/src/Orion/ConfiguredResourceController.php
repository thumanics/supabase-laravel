<?php

namespace SupabaseLaravel\Rest\Orion;

use Orion\Http\Controllers\Controller;

/**
 * Orion controller built from a `model` + `policy` entry of `rest.resources`,
 * for tables that have no hand-written Orion controller.
 *
 * Supported keys: model, policy, request, resource, filterable, sortable,
 * includes, always_includes, limit, max_limit.
 */
class ConfiguredResourceController extends Controller
{
    /**
     * @param  array<string, mixed>  $definition
     */
    public function __construct(protected array $definition)
    {
        $this->model = $definition['model'];
        $this->policy = $definition['policy'] ?? null;
        $this->request = $definition['request'] ?? null;
        $this->resource = $definition['resource'] ?? null;

        parent::__construct();
    }

    public function filterableBy(): array
    {
        return $this->definition['filterable'] ?? [];
    }

    public function sortableBy(): array
    {
        return $this->definition['sortable'] ?? [];
    }

    public function includes(): array
    {
        return $this->definition['includes'] ?? [];
    }

    public function alwaysIncludes(): array
    {
        return $this->definition['always_includes'] ?? [];
    }

    public function limit(): int
    {
        return (int) ($this->definition['limit'] ?? 15);
    }

    public function maxLimit(): ?int
    {
        return isset($this->definition['max_limit']) ? (int) $this->definition['max_limit'] : null;
    }
}
