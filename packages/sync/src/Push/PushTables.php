<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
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

    /** @var array<string, true> tables whose merge declaration names a column that cannot be pushed */
    private array $unsound = [];

    /** @var array<string, string> */
    private array $kinds = [];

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

    /**
     * How a conflict on `$column` is settled: `fields` (the other columns of the
     * mutation still go through, this one is reported) or `strict` (the whole
     * mutation conflicts, nothing is written). The column's own entry in
     * `merge_columns` wins over the table's `merge`; anything else is `strict`.
     */
    public function mergeMode(string $table, string $column): string
    {
        // A declaration that cannot be honoured is not half applied: the table is strict.
        if (isset($this->unsound[$table])) {
            return 'strict';
        }

        $mode = $this->config->get("sync.push.tables.{$table}.merge_columns.{$column}")
            ?? $this->config->get("sync.push.tables.{$table}.merge", 'strict');

        return $mode === 'fields' ? 'fields' : 'strict';
    }

    /**
     * Checks the merge declaration of a table against its pushable columns:
     * every member of a group and every key of `merge_columns` must be one,
     * and a group needs two members. When not, protection that would be
     * silently off fails closed instead: the whole table is `strict` (and a
     * warning is logged, once).
     *
     * @param  list<string>  $writable
     */
    public function audit(string $table, array $writable): void
    {
        if (isset($this->unsound[$table])) {
            return;
        }

        $declared = $this->config->get("sync.push.tables.{$table}.groups", []);
        $named = [];
        $malformed = ! is_array($declared);
        foreach (is_array($declared) ? $declared : [] as $group) {
            if (! is_array($group) || count($group) < 2) {
                $malformed = true;

                continue;
            }
            array_push($named, ...array_map('strval', $group));
        }
        $overrides = $this->config->get("sync.push.tables.{$table}.merge_columns", []);
        $named = [...$named, ...array_map('strval', array_keys(is_array($overrides) ? $overrides : []))];

        if (! $malformed && array_diff($named, $writable) === []) {
            return;
        }

        $this->unsound[$table] = true;
        Log::warning("sync.push.tables.{$table}: a group or a merge_columns entry names a column that cannot be pushed; the table is treated as strict.", ['unknown' => array_values(array_diff($named, $writable))]);
    }

    /**
     * How the values of a column are compared: `text` (exact strings),
     * `number`, `boolean`, `json` or `other` (dates and the rest).
     */
    public function kind(Model $model, string $column): string
    {
        $key = $model->getConnectionName().'|'.$model->getTable();
        if (! isset($this->kinds[$key.'|'.$column])) {
            foreach (Schema::connection($model->getConnectionName())->getColumns($model->getTable()) as $definition) {
                $name = strtolower($definition['type_name']);
                $this->kinds[$key.'|'.$definition['name']] = match (true) {
                    in_array($name, ['varchar', 'text', 'bpchar', 'char', 'citext', 'uuid', 'name'], true) => 'text',
                    in_array($name, ['int2', 'int4', 'int8', 'float4', 'float8', 'numeric', 'decimal', 'money', 'integer', 'bigint', 'smallint', 'float', 'double'], true) => 'number',
                    in_array($name, ['bool', 'boolean'], true) => 'boolean',
                    in_array($name, ['json', 'jsonb'], true) => 'json',
                    default => 'other',
                };
            }
            $this->kinds[$key.'|'.$column] ??= 'other';
        }

        return $this->kinds[$key.'|'.$column];
    }

    /**
     * The groups of columns that must change together: a conflict on one
     * member of a group is a conflict of all of them.
     *
     * @return list<list<string>>
     */
    public function groups(string $table): array
    {
        $declared = $this->config->get("sync.push.tables.{$table}.groups", []);
        if (! is_array($declared)) {
            return [];
        }

        $groups = [];
        foreach ($declared as $group) {
            if (is_array($group) && count($group) > 1) {
                $groups[] = array_values(array_map('strval', $group));
            }
        }

        return $groups;
    }
}
