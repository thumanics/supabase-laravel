<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Schema;

/**
 * PostgreSQL types to JSON Schema (OpenAPI 3.1) and TypeScript, as they
 * travel in a JSON response.
 *
 * Sources: PostgREST's OpenAPI output (`format` carries the PostgreSQL
 * type, https://docs.postgrest.org/en/stable/references/api/openapi.html)
 * and the TypeScript template of `supabase gen types` (supabase/postgres-meta,
 * src/server/templates/typescript.ts): every numeric type is a `number`,
 * json/jsonb a `Json`, dates and times strings, unknown types `unknown`.
 */
final class TypeMap
{
    private const INTEGERS = ['int2', 'int4', 'int8'];

    private const NUMBERS = ['float4', 'float8', 'numeric'];

    private const STRINGS = [
        'text', 'varchar', 'bpchar', 'char', 'name', 'citext', 'uuid',
        'date', 'time', 'timetz', 'timestamp', 'timestamptz', 'interval',
        'bytea', 'inet', 'cidr', 'macaddr', 'macaddr8', 'money', 'bit', 'varbit',
        'tsvector', 'tsquery', 'xml', 'oid', 'regclass', 'vector',
    ];

    private const JSON = ['json', 'jsonb'];

    /**
     * JSON Schema of a column's value (nullability included).
     *
     * @return array<string, mixed>
     */
    public static function jsonSchema(Column $column): array
    {
        $schema = $column->isArray()
            ? ['type' => 'array', 'items' => self::scalarSchema($column)]
            : self::scalarSchema($column);
        $schema['format'] = $column->isArray() ? $column->baseType().'[]' : self::formatOf($column);

        if ($column->maxLength !== null && ! $column->isArray()) {
            $schema['maxLength'] = $column->maxLength;
        }

        if ($column->nullable) {
            $schema = self::nullable($schema);
        }

        return $schema;
    }

    /**
     * TypeScript type of a column's value, `| null` when nullable.
     */
    public static function typeScript(Column $column): string
    {
        $type = self::scalarTypeScript($column);
        if ($column->isArray()) {
            $type = str_contains($type, '|') ? "({$type})[]" : "{$type}[]";
        }

        return $column->nullable ? "{$type} | null" : $type;
    }

    /**
     * @return array<string, mixed>
     */
    private static function scalarSchema(Column $column): array
    {
        $type = $column->baseType();

        return match (true) {
            $column->isEnum() => ['type' => 'string', 'enum' => $column->enumValues],
            in_array($type, self::INTEGERS, true) => ['type' => 'integer'],
            in_array($type, self::NUMBERS, true) => ['type' => 'number'],
            $type === 'bool' => ['type' => 'boolean'],
            in_array($type, self::STRINGS, true) => ['type' => 'string'],
            // json/jsonb and unknown types: any JSON value.
            default => [],
        };
    }

    private static function scalarTypeScript(Column $column): string
    {
        $type = $column->baseType();

        return match (true) {
            $column->isEnum() => implode(' | ', array_map(fn (string $label): string => self::literal($label), $column->enumValues)),
            in_array($type, self::INTEGERS, true), in_array($type, self::NUMBERS, true) => 'number',
            $type === 'bool' => 'boolean',
            in_array($type, self::STRINGS, true) => 'string',
            in_array($type, self::JSON, true) => 'Json',
            default => 'unknown',
        };
    }

    /**
     * PostgREST's `format`: the PostgreSQL type name.
     */
    private static function formatOf(Column $column): string
    {
        return $column->dataType === 'USER-DEFINED' ? $column->udtName : $column->dataType;
    }

    /**
     * OpenAPI 3.1 has no `nullable`: null joins the JSON Schema types.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function nullable(array $schema): array
    {
        if (! isset($schema['type'])) {
            return $schema;
        }

        $schema['type'] = [$schema['type'], 'null'];
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $schema['enum'][] = null;
        }

        return $schema;
    }

    public static function literal(string $value): string
    {
        return "'".addcslashes($value, "'\\")."'";
    }
}
