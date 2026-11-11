<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Actions;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use RuntimeException;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Vector\Indexing\EmbeddedTable;
use SupabaseLaravel\Vector\Indexing\EmbeddedTableRegistry;
use SupabaseLaravel\Vector\Schema\VectorSchema;

/**
 * What the Studio shows about the vector package (read-only, everything
 * comes from config/vector.php and the catalog): the pgvector extension,
 * the active embedding provider, and for each table of `vector.tables`
 * how many rows have an embedding. Never a key nor a provider URL.
 *
 * https://supabase.com/docs/guides/ai
 */
final class DescribeVector
{
    public function __construct(
        private readonly Repository $config,
        private readonly VectorSchema $schema,
        private readonly EmbeddedTableRegistry $tables,
        private readonly RlsManager $rls,
    ) {}

    /**
     * @return array{enabled: bool, extension: array<string, mixed>, provider: array<string, mixed>, queue: array<string, mixed>, tables: list<array<string, mixed>>}
     */
    public function status(): array
    {
        return [
            'enabled' => (bool) $this->config->get('vector.enabled', true),
            'extension' => $this->extension(),
            'provider' => $this->provider(),
            'queue' => [
                'connection' => $this->config->get('vector.queue.connection') ?: null,
                'queue' => (string) $this->config->get('vector.queue.queue', 'embeddings'),
            ],
            'tables' => array_values(array_map(fn (EmbeddedTable $table): array => $this->table($table), $this->tables->all())),
        ];
    }

    /**
     * @return array{postgres: bool, available: bool, installed: bool, version: string|null}
     */
    public function extension(): array
    {
        $installed = $this->schema->isInstalled();

        return [
            'postgres' => $this->schema->isPostgres(),
            'available' => $this->schema->isAvailable(),
            'installed' => $installed,
            'version' => $installed ? $this->schema->installedVersion() : null,
        ];
    }

    /**
     * @return array{name: string, driver: string, model: string|null, dimensions: int|null}
     */
    private function provider(): array
    {
        $name = (string) $this->config->get('vector.default', 'fake');
        $options = (array) $this->config->get("vector.drivers.{$name}", []);
        $dimensions = $options['dimensions'] ?? null;

        return [
            'name' => $name,
            'driver' => (string) ($options['driver'] ?? $name),
            'model' => isset($options['model']) ? (string) $options['model'] : null,
            'dimensions' => is_numeric($dimensions) ? (int) $dimensions : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function table(EmbeddedTable $table): array
    {
        $connection = $this->rls->connection();

        if (! $connection instanceof Connection) {
            throw new RuntimeException('vector: the status needs a PDO connection.');
        }

        $builder = $connection->getSchemaBuilder();
        $exists = $builder->hasTable($table->table);
        $hasColumn = $exists && $builder->hasColumn($table->table, $table->column);
        $rows = null;
        $embedded = null;

        if ($exists) {
            // Counted as the service role, like `vector:sync`: every row,
            // whatever the policies of the table.
            [$rows, $embedded] = $this->rls->asService(function () use ($table, $hasColumn): array {
                $query = $this->rls->connection()->table($table->table);

                return [$query->count(), $hasColumn ? (clone $query)->whereNotNull($table->column)->count() : null];
            });
        }

        return [
            'table' => $table->table,
            'sources' => $table->sources,
            'column' => $table->column,
            'hash_column' => $table->hashColumn,
            'dimensions' => $table->dimensions,
            'provider' => $table->provider,
            'exists' => $exists,
            'column_exists' => $hasColumn,
            'rows' => $rows,
            'embedded' => $embedded,
            'missing' => $rows !== null && $embedded !== null ? $rows - $embedded : null,
            // POST /rest/v1/rpc/match_{table} is served for the tables of config/rest.php.
            'searchable' => $hasColumn && array_key_exists($table->table, (array) $this->config->get('rest.resources', [])),
        ];
    }
}
