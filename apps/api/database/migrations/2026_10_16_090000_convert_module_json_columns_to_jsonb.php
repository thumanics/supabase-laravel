<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * json -> jsonb for the runtime module engine, with a GIN index where the
     * queries can actually use one.
     *
     * - `module_records.data`: every record filter (`=`, `in`, multiselect
     *   membership, per-module uniqueness) is a containment test
     *   `data @> '{"key": value}'`, served by `module_records_data_gin`.
     * - `modules.fields`, `modules.actions`, `modules.roles`: jsonb, no index.
     *   The definitions table holds a few dozen rows, and its only json
     *   predicate (Module::scopeVisibleTo) ORs `roles @> '["role"]'` with an
     *   emptiness test no GIN operator class can answer, so an index there
     *   would never be chosen.
     *
     * `jsonb_path_ops` is enough: the module engine only uses `@>`, and that
     * operator class is smaller and faster than the default `jsonb_ops`.
     *
     * The conversion is data-preserving (`USING col::jsonb`) so a database that
     * already ran the create migrations keeps its definitions and records.
     */
    private const COLUMNS = [
        'modules' => ['fields', 'actions', 'roles'],
        'module_records' => ['data'],
    ];

    private const INDEXES = [
        'module_records_data_gin' => ['module_records', 'data'],
    ];

    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("ALTER TABLE \"{$table}\" ALTER COLUMN \"{$column}\" TYPE jsonb USING \"{$column}\"::jsonb");
            }
        }

        foreach (self::INDEXES as $name => [$table, $column]) {
            DB::statement("CREATE INDEX IF NOT EXISTS \"{$name}\" ON \"{$table}\" USING gin (\"{$column}\" jsonb_path_ops)");
        }
    }

    public function down(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX IF EXISTS \"{$name}\"");
        }

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("ALTER TABLE \"{$table}\" ALTER COLUMN \"{$column}\" TYPE json USING \"{$column}\"::json");
            }
        }
    }

    /**
     * jsonb and GIN are PostgreSQL features; other drivers keep their json.
     */
    private function isPostgres(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }
};
