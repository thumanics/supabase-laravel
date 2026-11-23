<?php

declare(strict_types=1);

namespace App\Services\Studio\Ai;

use App\Services\Studio\DatabaseProbe;
use Illuminate\Support\Str;
use SupabaseLaravel\Rest\Schema\Column;
use SupabaseLaravel\Rest\Schema\ExposedSchema;
use Throwable;

/**
 * What the assistant tells the provider about the database: metadata only.
 *
 * - the tables the Data API exposes (rest.resources), with the columns a
 *   row shows (the $hidden attributes of the model are left out) and their
 *   types;
 * - the foreign keys between those columns;
 * - for a row policy, the targeted table of the `public` schema: its
 *   columns and the policies it already has.
 *
 * Never a row, a default value or an enum value, and the expression of an
 * existing policy goes without its literals. A table, a column or a policy
 * whose name is not a plain identifier is ignored. A column whose name looks
 * like a secret (studio.sql.masked_columns, realtime.always_hidden) is left
 * out, a table that holds secrets (realtime.unpublishable and
 * studio.ai.refused_tables: tokens, sessions, jobs, cache, vault...) is
 * neither described nor accepted as a target. The text
 * is bounded: a number of tables, of columns per table and of characters.
 */
class AiSchemaContext
{
    public const IDENTIFIER = '/^[a-z_][a-z0-9_]{0,62}$/';

    /** One scan from the left: a quoted identifier (kept), a dollar-quoted string, a string, a number. */
    private const VALUES = '/"(?:[^"]|"")*"|(?<![A-Za-z0-9_$])\$([A-Za-z_][A-Za-z0-9_]*|)\$.*?\$\1\$|\'(?:[^\']|\'\')*\'|(?<![A-Za-z0-9_$."])\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/s';

    public function __construct(
        private readonly ExposedSchema $schema,
        private readonly DatabaseProbe $probe,
    ) {}

    /**
     * May this table be described to the provider and targeted by a policy?
     */
    public function isSecretTable(string $table): bool
    {
        return Str::is(array_merge((array) config('realtime.unpublishable', []), (array) config('studio.ai.refused_tables', [])), $table);
    }

    public function isMaskedColumn(string $column): bool
    {
        $pattern = (string) config('studio.sql.masked_columns', '');

        return ($pattern !== '' && preg_match($pattern, $column) === 1)
            || Str::is((array) config('realtime.always_hidden', []), $column);
    }

    /**
     * Does the table exist in the `public` schema?
     */
    public function tableExists(string $table): bool
    {
        if (preg_match(self::IDENTIFIER, $table) !== 1) {
            return false;
        }

        try {
            return $this->probe->rows(
                "select 1 as found from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relkind in ('r', 'p') and c.relname = ?",
                [$table],
            ) !== [];
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The schema as text, for the provider. $target: the table of a policy.
     */
    public function describe(?string $target = null): string
    {
        $tables = $this->tables();

        // The targeted table comes first: it is what the limits must keep.
        if ($target !== null && ! $this->isSecretTable($target)) {
            $tables = [$target => $tables[$target] ?? $this->catalogColumns($target)] + $tables;
        }

        $tables = array_slice($tables, 0, max(1, (int) config('studio.ai.max_context_tables', 60)), true);
        $lines = [];

        foreach ($tables as $name => $columns) {
            $lines[] = 'table '.$name.' ('.implode(', ', array_map(
                static fn (array $column): string => $column['name'].' '.$column['type'].($column['primary'] ? ' primary key' : ''),
                $columns,
            )).')';

            if ($name === $target) {
                foreach ($this->policies($name) as $policy) {
                    $lines[] = 'existing policy on '.$name.': '.$policy;
                }
            }
        }

        foreach ($this->foreignKeys($tables) as $key) {
            $lines[] = 'foreign key '.$key;
        }

        return $this->bounded($lines);
    }

    /**
     * The exposed tables: database table => columns.
     *
     * @return array<string, list<array{name: string, type: string, primary: bool}>>
     */
    private function tables(): array
    {
        $tables = [];

        try {
            foreach ($this->schema->tables() as $table) {
                if ($this->isSecretTable($table->table) || preg_match(self::IDENTIFIER, $table->table) !== 1) {
                    continue;
                }

                $columns = [];
                foreach ($table->rowColumns() as $column) {
                    if ($this->isDescribedColumn($column->name)) {
                        $columns[] = ['name' => $column->name, 'type' => $this->typeOf($column), 'primary' => $column->primaryKey];
                    }
                }

                if ($columns !== []) {
                    $tables[$table->table] = $this->capped($columns);
                }
            }
        } catch (Throwable) {
            // The provider then works without the schema.
        }

        return $tables;
    }

    private function typeOf(Column $column): string
    {
        return $column->dataType === 'USER-DEFINED' ? $column->udtName : $column->dataType;
    }

    /**
     * The columns of a table the Data API does not expose, from the catalog.
     *
     * @return list<array{name: string, type: string, primary: bool}>
     */
    private function catalogColumns(string $table): array
    {
        try {
            $rows = $this->probe->rows(<<<'SQL'
                select a.attname as name, format_type(a.atttypid, null) as type
                from pg_attribute a
                join pg_class c on c.oid = a.attrelid
                join pg_namespace n on n.oid = c.relnamespace
                where n.nspname = 'public' and c.relkind in ('r', 'p') and c.relname = ?
                  and a.attnum > 0 and not a.attisdropped
                order by a.attnum
                SQL, [$table]);
        } catch (Throwable) {
            return [];
        }

        $columns = [];
        foreach ($rows as $row) {
            $name = (string) $row->name;

            if ($this->isDescribedColumn($name)) {
                $columns[] = ['name' => $name, 'type' => (string) $row->type, 'primary' => false];
            }
        }

        return $this->capped($columns);
    }

    /**
     * Foreign keys whose two ends are described columns.
     *
     * @param  array<string, list<array{name: string, type: string, primary: bool}>>  $tables
     * @return list<string>
     */
    private function foreignKeys(array $tables): array
    {
        if ($tables === []) {
            return [];
        }

        try {
            $rows = $this->probe->rows(<<<'SQL'
                select cl.relname as "table", a.attname as "column", fcl.relname as ref_table, fa.attname as ref_column
                from pg_constraint c
                join pg_class cl on cl.oid = c.conrelid
                join pg_namespace n on n.oid = cl.relnamespace
                join pg_class fcl on fcl.oid = c.confrelid
                join unnest(c.conkey) with ordinality as k(attnum, ord) on true
                join unnest(c.confkey) with ordinality as fk(attnum, ord) on fk.ord = k.ord
                join pg_attribute a on a.attrelid = c.conrelid and a.attnum = k.attnum
                join pg_attribute fa on fa.attrelid = c.confrelid and fa.attnum = fk.attnum
                where c.contype = 'f' and n.nspname = 'public'
                order by cl.relname, a.attname
                SQL);
        } catch (Throwable) {
            return [];
        }

        $known = array_map(static fn (array $columns): array => array_column($columns, 'name'), $tables);
        $keys = [];

        foreach ($rows as $row) {
            if (in_array($row->column, $known[$row->table] ?? [], true) && in_array($row->ref_column, $known[$row->ref_table] ?? [], true)) {
                $keys[] = "{$row->table}.{$row->column} -> {$row->ref_table}.{$row->ref_column}";
            }
        }

        return $keys;
    }

    /**
     * The policies of the targeted table, one line each.
     *
     * @return list<string>
     */
    private function policies(string $table): array
    {
        try {
            $rows = $this->probe->rows(<<<'SQL'
                select p.polname as name,
                       case p.polcmd when 'r' then 'select' when 'a' then 'insert' when 'w' then 'update' when 'd' then 'delete' else 'all' end as command,
                       pg_get_expr(p.polqual, p.polrelid) as "using",
                       pg_get_expr(p.polwithcheck, p.polrelid) as "check"
                from pg_policy p
                join pg_class c on c.oid = p.polrelid
                join pg_namespace n on n.oid = c.relnamespace
                where n.nspname = 'public' and c.relname = ?
                order by p.polname
                limit 30
                SQL, [$table]);
        } catch (Throwable) {
            return [];
        }

        $rows = array_values(array_filter($rows, static fn (object $row): bool => preg_match(self::IDENTIFIER, (string) $row->name) === 1));

        return array_map(fn (object $row): string => Str::limit(sprintf(
            '%s for %s%s%s',
            $row->name,
            $row->command,
            $row->using !== null ? ' using ('.DatabaseProbe::clean($this->withoutValues((string) $row->using)).')' : '',
            $row->check !== null ? ' with check ('.DatabaseProbe::clean($this->withoutValues((string) $row->check)).')' : '',
        ), 600), $rows);
    }

    /**
     * A policy expression without the values it compares with: every string
     * (quoted or dollar-quoted) and every number but 0 and 1 becomes '…'. The
     * names (columns, functions, quoted identifiers) stay.
     */
    private function withoutValues(string $expression): string
    {
        $bare = preg_replace_callback(
            self::VALUES,
            static fn (array $match): string => $match[0][0] === '"' || in_array($match[0], ['0', '1'], true) ? $match[0] : "'…'",
            $expression,
        );

        return is_string($bare) ? $bare : "'…'";
    }

    /**
     * Only a plain identifier is described: any other name could carry text
     * meant for the provider. A name that looks like a secret is left out.
     */
    private function isDescribedColumn(string $column): bool
    {
        return preg_match(self::IDENTIFIER, $column) === 1 && ! $this->isMaskedColumn($column);
    }

    /**
     * @param  list<array{name: string, type: string, primary: bool}>  $columns
     * @return list<array{name: string, type: string, primary: bool}>
     */
    private function capped(array $columns): array
    {
        return array_slice($columns, 0, max(1, (int) config('studio.ai.max_context_columns', 60)));
    }

    /**
     * Whole lines up to the character limit.
     *
     * @param  list<string>  $lines
     */
    private function bounded(array $lines): string
    {
        $limit = max(200, (int) config('studio.ai.max_context_chars', 12000));
        $text = '';

        foreach ($lines as $line) {
            if (strlen($text) + strlen($line) + 1 > $limit) {
                break;
            }
            $text .= $line."\n";
        }

        return rtrim($text);
    }
}
