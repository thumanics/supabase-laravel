<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Indexing;

use Illuminate\Contracts\Config\Repository;

/**
 * The tables declared in `config('vector.tables')`, read once per process
 * (flush() after changing the config, e.g. in tests).
 */
class EmbeddedTableRegistry
{
    /** @var array<string, EmbeddedTable>|null */
    private ?array $tables = null;

    public function __construct(private readonly Repository $config) {}

    public function find(string $table): ?EmbeddedTable
    {
        return $this->all()[$table] ?? null;
    }

    /**
     * @return array<string, EmbeddedTable>
     */
    public function all(): array
    {
        if ($this->tables !== null) {
            return $this->tables;
        }

        $tables = [];
        $separator = (string) $this->config->get('vector.separator', "\n\n");

        foreach ((array) $this->config->get('vector.tables', []) as $table => $entry) {
            $table = (string) $table;
            $tables[$table] = EmbeddedTable::fromConfig($table, is_array($entry) ? $entry : ['sources' => $entry], $separator);
        }

        return $this->tables = $tables;
    }

    public function flush(): void
    {
        $this->tables = null;
    }
}
