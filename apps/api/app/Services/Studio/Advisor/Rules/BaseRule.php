<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\AdvisorRule;
use App\Services\Studio\DatabaseProbe;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;

/**
 * What the rules share: a probe with the timeout of the advisor, the quoting
 * of identifiers for the suggested SQL and the tables of the Data API.
 */
abstract class BaseRule implements AdvisorRule
{
    /** Schemas that belong to PostgreSQL itself (and its toast / temp ones). */
    protected const SYSTEM_SCHEMAS_SQL = "n.nspname not in ('pg_catalog', 'information_schema', 'pg_toast') and n.nspname not like 'pg\\_temp\\_%' and n.nspname not like 'pg\\_toast\\_temp\\_%'";

    public function __construct(protected readonly DatabaseProbe $probe) {}

    /**
     * @param  list<mixed>  $bindings
     * @return list<object>
     */
    protected function rows(string $sql, array $bindings = []): array
    {
        return $this->probe->rows($sql, $bindings, (int) config('studio.advisor.timeout_ms', 8000));
    }

    protected function setting(string $key, mixed $default = null): mixed
    {
        return config('studio.advisor.'.$key, $default);
    }

    protected function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    protected function qualified(string $schema, string $name): string
    {
        return $this->quote($schema).'.'.$this->quote($name);
    }

    /**
     * The tables the Data API serves (packages/rest registry), by name.
     *
     * @return list<string>
     */
    protected function exposedTables(): array
    {
        return array_map(
            static fn ($definition): string => $definition->table,
            app(ResourceRegistry::class)->all(),
        );
    }

    protected function isExposed(string $schema, string $table): bool
    {
        return $schema === 'public' && in_array($table, $this->exposedTables(), true);
    }

    /**
     * Laravel's own tables, granted to anon / authenticated on purpose
     * (config rls.grants.internal: sessions, cache, settings...): a plain
     * name, or the key of an entry that names its roles
     * ('permissions' => ['authenticated']).
     *
     * @return list<string>
     */
    protected function internalTables(): array
    {
        $tables = [];

        foreach ((array) config('rls.grants.internal', []) as $key => $value) {
            if (is_string($key)) {
                $tables[] = $key;
            } elseif (is_string($value)) {
                $tables[] = $value;
            }
        }

        return $tables;
    }

    /**
     * An internal table (internalTables()) of `public` that the Data API
     * does not serve: no client reaches it, the framework does.
     */
    protected function isInternal(string $schema, string $table): bool
    {
        return $schema === 'public' && in_array($table, $this->internalTables(), true) && ! $this->isExposed($schema, $table);
    }

    /**
     * A PHP regular expression ("/…/i") as PostgreSQL takes it: the pattern
     * and whether it ignores the case.
     *
     * @return array{0: string, 1: bool}
     */
    protected function posix(string $pattern): array
    {
        $delimiter = $pattern[0] ?? '/';
        $end = strrpos($pattern, $delimiter);
        $flags = $end === false ? '' : substr($pattern, $end + 1);

        return [substr($pattern, 1, max(0, ($end === false ? strlen($pattern) : $end) - 1)), str_contains($flags, 'i')];
    }

    /** `?` placeholders for a list. */
    protected function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }
}
