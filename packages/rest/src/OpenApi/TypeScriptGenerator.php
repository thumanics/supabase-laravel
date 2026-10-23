<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\OpenApi;

use SupabaseLaravel\Rest\Schema\Column;
use SupabaseLaravel\Rest\Schema\ExposedTable;
use SupabaseLaravel\Rest\Schema\TypeMap;

/**
 * TypeScript types of the exposed tables, in the shape of
 * `supabase gen types typescript`: `Database['public']['Tables'][name]`
 * with `Row`, `Insert` and `Update`, plus the `Tables<>`, `TablesInsert<>`
 * and `TablesUpdate<>` helpers.
 *
 * Source: https://supabase.com/docs/guides/api/rest/generating-types and its
 * template, supabase/postgres-meta src/server/templates/typescript.ts.
 * Deterministic output (tables and columns sorted by name, no date), so CI
 * can regenerate the file and compare it with the committed one.
 */
class TypeScriptGenerator
{
    private const EMPTY = '{ [_ in never]: never }';

    /**
     * @param  list<ExposedTable>  $tables
     */
    public function generate(array $tables): string
    {
        $lines = [
            '/**',
            ' * Types of the Data API (/rest/v1), generated from apps/api/config/rest.php',
            ' * and the PostgreSQL schema by packages/rest. Do not edit: from apps/api, run',
            ' *   php artisan rest:openapi --types=../web/src/app/core/data-client/database.types.ts',
            ' * after a migration or a change of the exposed tables (CI checks it).',
            ' *',
            ' * `Insert` and `Update` list the mass-assignable columns, plus the primary',
            ' * key even when the model does not mass-assign it: there it only serves',
            ' * upserts (`upsert()`, Prefer: resolution) to find the existing row, and a',
            ' * plain insert or an update ignores it (comment on the property).',
            ' *',
            ' * Shape of `supabase gen types typescript`',
            ' * (https://supabase.com/docs/guides/api/rest/generating-types).',
            ' */',
            '',
            'export type Json =',
            '  | string',
            '  | number',
            '  | boolean',
            '  | null',
            '  | { [key: string]: Json | undefined }',
            '  | Json[];',
            '',
            'export type Database = {',
            '  public: {',
            ...$this->tables($tables),
            '    Views: '.self::EMPTY.';',
            '    Functions: '.self::EMPTY.';',
            ...$this->enums($tables),
            '    CompositeTypes: '.self::EMPTY.';',
            '  };',
            '};',
            '',
            "type PublicSchema = Database['public'];",
            '',
            "export type TableName = keyof PublicSchema['Tables'];",
            '',
            "export type Tables<T extends TableName> = PublicSchema['Tables'][T]['Row'];",
            '',
            'export type TablesInsert<T extends TableName> =',
            "  PublicSchema['Tables'][T]['Insert'];",
            '',
            'export type TablesUpdate<T extends TableName> =',
            "  PublicSchema['Tables'][T]['Update'];",
        ];

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<ExposedTable>  $tables
     * @return list<string>
     */
    private function tables(array $tables): array
    {
        if ($tables === []) {
            return ['    Tables: '.self::EMPTY.';'];
        }

        $lines = ['    Tables: {'];
        foreach ($tables as $table) {
            $lines[] = '      '.$this->key($table->name).': {';
            array_push($lines, ...$this->object('Row', $table->rowColumns(), fn (Column $column): string => $this->key($column->name).': '.TypeMap::typeScript($column)));
            array_push($lines, ...$this->object(
                'Insert',
                $table->writableColumns(),
                fn (Column $column): string => $this->writeProperty($column, ! $column->isOptionalOnInsert()),
                fn (Column $column): ?string => $table->isUpsertOnly($column) ? 'Upsert key only: not mass-assignable, a plain insert ignores it.' : null,
            ));
            array_push($lines, ...$this->object(
                'Update',
                $table->writableColumns(),
                fn (Column $column): string => $this->writeProperty($column, false),
                fn (Column $column): ?string => $table->isUpsertOnly($column) ? 'Not mass-assignable: an update ignores it.' : null,
            ));
            $lines[] = '        Relationships: [];';
            $lines[] = '      };';
        }
        $lines[] = '    };';

        return $lines;
    }

    /**
     * Enum types used by the exposed columns.
     *
     * @param  list<ExposedTable>  $tables
     * @return list<string>
     */
    private function enums(array $tables): array
    {
        $enums = [];
        foreach ($tables as $table) {
            foreach ($table->columns as $column) {
                if ($column->isEnum()) {
                    $enums[$column->baseType()] = implode(' | ', array_map(TypeMap::literal(...), $column->enumValues));
                }
            }
        }

        if ($enums === []) {
            return ['    Enums: '.self::EMPTY.';'];
        }

        ksort($enums, SORT_STRING);
        $lines = ['    Enums: {'];
        foreach ($enums as $name => $union) {
            $lines[] = '      '.$this->key((string) $name).': '.$union.';';
        }
        $lines[] = '    };';

        return $lines;
    }

    /**
     * @param  list<Column>  $columns
     * @param  callable(Column): string  $property
     * @param  (callable(Column): ?string)|null  $comment  JSDoc of the property, if any
     * @return list<string>
     */
    private function object(string $name, array $columns, callable $property, ?callable $comment = null): array
    {
        if ($columns === []) {
            return ['        '.$name.': '.self::EMPTY.';'];
        }

        usort($columns, fn (Column $a, Column $b): int => strcmp($a->name, $b->name));

        $lines = ['        '.$name.': {'];
        foreach ($columns as $column) {
            $note = $comment === null ? null : $comment($column);
            if ($note !== null) {
                $lines[] = '          /** '.$note.' */';
            }
            $lines[] = '          '.$property($column).';';
        }
        $lines[] = '        };';

        return $lines;
    }

    /**
     * Generated columns cannot be written: `?: never`, like supabase.
     */
    private function writeProperty(Column $column, bool $required): string
    {
        if ($column->generated) {
            return $this->key($column->name).'?: never';
        }

        return $this->key($column->name).($required ? ': ' : '?: ').TypeMap::typeScript($column);
    }

    private function key(string $name): string
    {
        return preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $name) === 1 ? $name : TypeMap::literal($name);
    }
}
