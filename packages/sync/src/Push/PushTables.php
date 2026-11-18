<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Which synchronised tables accept pushed updates, which columns a mutation
 * may change, and which of them skip the conflict check.
 *
 * A table is read-only for synchronisation unless `sync.push.tables` lists it.
 * The writable columns are the model's own (fillable, not hidden, not the key,
 * not a timestamp, present in the table), narrowed, never widened, by the
 * `columns` of the table's entry.
 */
class PushTables
{
    /** @var array<string, list<string>> */
    private array $columns = [];

    public function __construct(private readonly Repository $config) {}

    public function accepts(string $table): bool
    {
        return is_array($this->config->get("sync.push.tables.{$table}"));
    }

    /**
     * Whether the table accepts this kind of mutation (`update`, `insert`,
     * `delete`): the `operations` of its entry, `update` alone by default.
     */
    public function allows(string $table, string $kind): bool
    {
        $operations = $this->config->get("sync.push.tables.{$table}.operations", [Mutation::UPDATE]);

        return is_array($operations) && in_array($kind, $operations, true);
    }

    /**
     * @return list<string>
     */
    public function writable(string $table, Model $model): array
    {
        $key = $table."\0".$model::class;
        if (isset($this->columns[$key])) {
            return $this->columns[$key];
        }

        $schemaColumns = Schema::connection($model->getConnectionName())->getColumnListing($model->getTable());
        $never = [$model->getKeyName(), $model->getCreatedAtColumn(), $model->getUpdatedAtColumn(), 'deleted_at', ...$model->getHidden()];

        $writable = array_values(array_filter(
            $schemaColumns,
            static fn (string $column): bool => ! in_array($column, $never, true) && $model->isFillable($column),
        ));

        $declared = $this->config->get("sync.push.tables.{$table}.columns");
        if (is_array($declared)) {
            $writable = array_values(array_intersect($writable, array_map('strval', $declared)));
        }

        return $this->columns[$key] = $writable;
    }

    /**
     * Every column of the table the API may name in a base: all but the hidden ones.
     *
     * @return list<string>
     */
    public function known(Model $model): array
    {
        $key = 'known'."\0".$model::class;
        if (isset($this->columns[$key])) {
            return $this->columns[$key];
        }

        $schemaColumns = Schema::connection($model->getConnectionName())->getColumnListing($model->getTable());

        return $this->columns[$key] = array_values(array_filter(
            $schemaColumns,
            static fn (string $column): bool => ! in_array($column, $model->getHidden(), true),
        ));
    }

    /**
     * Whether `$column` skips the conflict check: the table is declared
     * `last_write_wins => true`, or lists the column.
     */
    public function lastWriteWins(string $table, string $column): bool
    {
        $setting = $this->config->get("sync.push.tables.{$table}.last_write_wins", false);

        if (is_array($setting)) {
            return in_array($column, $setting, true);
        }

        return $setting === true;
    }
}
