<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Publications;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use SupabaseLaravel\Realtime\Schema\PublicationSchema;
use Throwable;

/**
 * What protects a table published from the Studio, where no developer
 * reviews the publication as they do for config('realtime.publications'):
 *
 *  - the columns that are always hidden: the $hidden attributes of the
 *    Eloquent model of the table and every column matching
 *    config('realtime.always_hidden') (password, remember_token, any name
 *    containing password, secret or token);
 *  - whether the row level security of the table filters by row, in which
 *    case the `table` visibility (every change to every subscriber) would
 *    bypass its policies.
 */
class PublicationGuard
{
    public function __construct(
        protected PublicationSchema $schema,
        protected Repository $config,
        protected Application $app,
    ) {}

    /**
     * The requested hidden columns, then the sensitive ones of the table in
     * the order of its columns.
     *
     * @param  list<string>  $requested
     * @return list<string>
     */
    public function hidden(string $table, array $requested = []): array
    {
        return array_values(array_unique([...$requested, ...$this->sensitiveColumns($table)]));
    }

    /**
     * @return list<string>
     */
    public function sensitiveColumns(string $table): array
    {
        $patterns = array_map(
            static fn (mixed $pattern): string => strtolower((string) $pattern),
            (array) $this->config->get('realtime.always_hidden', []),
        );
        $modelHidden = $this->modelHidden($table);

        return array_values(array_filter(
            $this->schema->connection()->getSchemaBuilder()->getColumnListing($table),
            static fn (string $column): bool => in_array($column, $modelHidden, true)
                || ($patterns !== [] && Str::is($patterns, strtolower($column))),
        ));
    }

    /**
     * True when row level security is enabled on the table and its SELECT
     * policies are not all `using (true)`: some subscribers see some rows
     * only (or, without any policy, none).
     */
    public function filtersByRow(string $table): bool
    {
        $connection = $this->schema->connection();
        $name = $this->schema->prefix().$table;

        $enabled = $connection->scalar(
            "select c.relrowsecurity from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relname = ?",
            [$name],
        );

        if ($enabled !== true) {
            return false;
        }

        $policies = $connection->select(
            "select qual from pg_policies where schemaname = 'public' and tablename = ? and cmd in ('SELECT', 'ALL')",
            [$name],
        );

        if ($policies === []) {
            return true;
        }

        foreach ($policies as $policy) {
            if (strtolower(trim((string) $policy->qual)) !== 'true') {
                return true;
            }
        }

        return false;
    }

    /**
     * The $hidden attributes of the model whose table this is: the classes
     * of config('realtime.models'), of the auth providers and of app/Models.
     *
     * @return list<string>
     */
    protected function modelHidden(string $table): array
    {
        $hidden = [];

        foreach ($this->candidateModels($table) as $class) {
            if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            try {
                $model = new $class;

                if ($model->getTable() === $table) {
                    $hidden = [...$hidden, ...array_map('strval', $model->getHidden())];
                }
            } catch (Throwable) {
                // An abstract or broken class is not the model of the table.
            }
        }

        return array_values(array_unique($hidden));
    }

    /**
     * @return list<mixed>
     */
    protected function candidateModels(string $table): array
    {
        $classes = [];
        $declared = (array) $this->config->get('realtime.models', []);

        if (isset($declared[$table])) {
            $classes[] = $declared[$table];
        }

        foreach ((array) $this->config->get('auth.providers', []) as $provider) {
            $classes[] = is_array($provider) ? ($provider['model'] ?? null) : null;
        }

        $directory = $this->app->path('Models');

        foreach (is_dir($directory) ? (glob($directory.DIRECTORY_SEPARATOR.'*.php') ?: []) : [] as $file) {
            $classes[] = $this->app->getNamespace().'Models\\'.basename($file, '.php');
        }

        return $classes;
    }
}
