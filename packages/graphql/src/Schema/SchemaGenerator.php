<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Nuwave\Lighthouse\Schema\Source\SchemaSourceProvider;
use SupabaseLaravel\GraphQL\Schema\Scalars\BigFloat;
use SupabaseLaravel\GraphQL\Schema\Scalars\BigInt;
use SupabaseLaravel\GraphQL\Schema\Scalars\Date;
use SupabaseLaravel\GraphQL\Schema\Scalars\Datetime;
use SupabaseLaravel\GraphQL\Schema\Scalars\Json;
use SupabaseLaravel\GraphQL\Schema\Scalars\Time;
use SupabaseLaravel\GraphQL\Schema\Scalars\Uuid;
use SupabaseLaravel\Rest\Orion\GatewayFactory;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Schema\Column;
use SupabaseLaravel\Rest\Schema\ExposedSchema;

/**
 * The GraphQL schema (SDL) of the tables the Data API exposes, generated
 * from the same catalogue as its OpenAPI document: `rest.resources` says
 * which tables exist, information_schema gives their columns, the Orion
 * controller and the model of each table say what may be read, written,
 * filtered and sorted. Relations follow the single-column foreign keys
 * between two exposed tables.
 *
 * Every field that reaches the database carries `@rest`, which hands it to
 * the Data API's own services: nothing here grants access to anything.
 *
 * Must run as the owner of the tables (see DatabaseSchema), i.e. before the
 * Row Level Security middleware switches role; Lighthouse then caches the
 * parsed result.
 */
class SchemaGenerator implements SchemaSourceProvider
{
    private const SCALARS = [
        'BigInt' => BigInt::class,
        'BigFloat' => BigFloat::class,
        'UUID' => Uuid::class,
        'Datetime' => Datetime::class,
        'Date' => Date::class,
        'Time' => Time::class,
        'JSON' => Json::class,
    ];

    private const TYPES = [
        'int2' => 'Int', 'int4' => 'Int', 'int8' => 'BigInt',
        'float4' => 'Float', 'float8' => 'Float', 'numeric' => 'BigFloat',
        'bool' => 'Boolean', 'uuid' => 'UUID',
        'timestamp' => 'Datetime', 'timestamptz' => 'Datetime', 'date' => 'Date', 'time' => 'Time', 'timetz' => 'Time',
        'json' => 'JSON', 'jsonb' => 'JSON',
        'text' => 'String', 'varchar' => 'String', 'bpchar' => 'String', 'char' => 'String', 'name' => 'String',
        'citext' => 'String', 'interval' => 'String', 'bytea' => 'String', 'inet' => 'String', 'cidr' => 'String',
        'macaddr' => 'String', 'macaddr8' => 'String', 'money' => 'String', 'bit' => 'String', 'varbit' => 'String',
        'tsvector' => 'String', 'tsquery' => 'String', 'xml' => 'String', 'oid' => 'String', 'regclass' => 'String',
    ];

    /** Types whose values have an order: they get gt/gte/lt/lte. */
    private const ORDERED = ['Int', 'BigInt', 'Float', 'BigFloat', 'Datetime', 'Date', 'Time', 'String'];

    private const RESERVED = [
        'Query', 'Mutation', 'Subscription', 'PageInfo', 'OrderByDirection', 'FilterIs', 'NullFilter',
        'Int', 'Float', 'String', 'Boolean', 'ID',
    ];

    /** @var array<string, true> names of the types already emitted or reserved */
    private array $names = [];

    /** @var array<string, string> enum type name by PostgreSQL type */
    private array $enums = [];

    /** @var array<string, string> SDL of the enums and of the per-type filters, by type name */
    private array $shared = [];

    public function __construct(
        private readonly ExposedSchema $exposed,
        private readonly ResourceRegistry $registry,
        private readonly GatewayFactory $gateways,
        private readonly ForeignKeyReader $foreignKeys,
    ) {}

    public function getSchemaString(): string
    {
        $this->names = array_fill_keys([...self::RESERVED, ...array_keys(self::SCALARS)], true);
        $this->enums = [];
        $this->shared = [];

        $entries = $this->entries();
        $relations = $this->relations($entries);

        $types = [];
        $queries = [];
        $mutations = [];
        foreach ($entries as $entry) {
            $types[] = $this->tableTypes($entry, $relations[$entry->table->name] ?? []);
            array_push($queries, ...$this->queryFields($entry));
            array_push($mutations, ...$this->mutationFields($entry));
        }

        $scalars = [];
        foreach (self::SCALARS as $name => $class) {
            $scalars[] = "scalar {$name} @scalar(class: ".self::quote($class).')';
        }

        return implode("\n\n", array_filter([
            implode("\n", $scalars),
            <<<'GRAPHQL'
                enum OrderByDirection {
                  AscNullsFirst
                  AscNullsLast
                  DescNullsFirst
                  DescNullsLast
                }

                enum FilterIs {
                  NULL
                  NOT_NULL
                }

                "Filter of a column that only supports the NULL test (json, arrays)."
                input NullFilter {
                  is: FilterIs
                }

                type PageInfo {
                  hasNextPage: Boolean!
                  hasPreviousPage: Boolean!
                }
                GRAPHQL,
            implode("\n\n", $this->shared),
            implode("\n\n", $types),
            // GraphQL requires a Query type with at least one field.
            "type Query {\n".($queries === [] ? '  _empty: Boolean @rest(action: "nothing")' : implode("\n", $queries))."\n}",
            $mutations === [] ? null : "type Mutation {\n".implode("\n", $mutations)."\n}",
        ]))."\n";
    }

    /**
     * The exposed tables that can be named in GraphQL, with unique type and
     * field names.
     *
     * @return list<TableEntry>
     */
    private function entries(): array
    {
        $entries = [];
        $fields = [];
        foreach ($this->exposed->tables() as $table) {
            $definition = $this->registry->find($table->name);
            $identifier = str_replace('-', '_', $table->name);
            if ($definition === null || ! TableEntry::isName($identifier)) {
                continue;
            }

            $field = Str::camel($identifier);
            $type = Str::studly($identifier);
            if (isset($fields[$field])) {
                continue;
            }
            // The suffixes of the types derived from a table are reserved with it.
            while ($this->taken($type, ['', 'Connection', 'Filter', 'OrderBy', 'InsertInput', 'UpdateInput', 'MutationResponse'])) {
                $type .= 'Table';
            }
            foreach (['', 'Connection', 'Filter', 'OrderBy', 'InsertInput', 'UpdateInput', 'MutationResponse'] as $suffix) {
                $this->names[$type.$suffix] = true;
            }
            $fields[$field] = true;

            $connection = $this->gateways->make($definition)->model()->getConnection();
            $entries[] = new TableEntry($table, $type, $field, (string) $connection->getName(), $connection->getName().'|'.$table->table);
        }

        return $entries;
    }

    /**
     * @param  list<string>  $suffixes
     */
    private function taken(string $type, array $suffixes): bool
    {
        foreach ($suffixes as $suffix) {
            if (isset($this->names[$type.$suffix])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Relation fields of every table, by table name: for each foreign key
     * between two exposed tables, the referenced row on the referencing
     * side and the collection of referencing rows on the other side.
     *
     * A relation is resolved by reading the related table through the Data
     * API with a filter on the join column, so it only exists when that
     * column is filterable there: it gives nothing a second REST request
     * would not give. When several entries of `rest.resources` serve the
     * same database table, relations point to the one named after it (or
     * the first one).
     *
     * @param  list<TableEntry>  $entries
     * @return array<string, list<string>>
     */
    private function relations(array $entries): array
    {
        /** @var array<string, TableEntry> $targets */
        $targets = [];
        /** @var array<string, Connection> $connections */
        $connections = [];
        foreach ($entries as $entry) {
            if (! isset($targets[$entry->location]) || $entry->table->name === $entry->table->table) {
                $targets[$entry->location] = $entry;
            }
            $definition = $this->registry->find($entry->table->name);
            if ($definition !== null && ! isset($connections[$entry->connection])) {
                $connections[$entry->connection] = $this->gateways->make($definition)->model()->getConnection();
            }
        }

        /** @var array<string, list<ForeignKey>> $foreignKeys */
        $foreignKeys = [];
        foreach ($connections as $name => $connection) {
            $foreignKeys[$name] = $this->foreignKeys->read($connection);
        }

        $relations = [];
        foreach ($entries as $entry) {
            $used = array_fill_keys(array_map(fn (Column $column): string => $column->name, $entry->table->columns), true);
            $fields = [];
            // A relation is followed from a column of the parent: only one the
            // caller may read, or the related row would give its value away.
            $readable = array_map(fn (Column $column): string => $column->name, $entry->rowColumns());

            foreach ($foreignKeys[$entry->connection] ?? [] as $foreignKey) {
                $target = $targets[$entry->connection.'|'.$foreignKey->foreignTable] ?? null;
                if ($foreignKey->table !== $entry->table->table || $target === null || ! $target->isFilterable($foreignKey->foreignColumn) || ! in_array($foreignKey->column, $readable, true)) {
                    continue;
                }

                $name = str_ends_with($foreignKey->column, '_id') && strlen($foreignKey->column) > 3
                    ? substr($foreignKey->column, 0, -3)
                    : $foreignKey->column.'_'.$target->field;
                if (isset($used[$name])) {
                    $name = $target->field.'By'.Str::studly($foreignKey->column);
                }
                if (isset($used[$name]) || ! TableEntry::isName($name)) {
                    continue;
                }
                $used[$name] = true;
                $fields[] = "  {$name}: {$target->type} ".$this->directive('one', $target, $foreignKey->foreignColumn, $foreignKey->column);
            }

            $incoming = array_values(array_filter($foreignKeys[$entry->connection] ?? [], function (ForeignKey $foreignKey) use ($entry, $targets, $readable): bool {
                $child = $targets[$entry->connection.'|'.$foreignKey->table] ?? null;

                return $foreignKey->foreignTable === $entry->table->table && $child !== null && $child->isFilterable($foreignKey->column) && in_array($foreignKey->foreignColumn, $readable, true);
            }));
            $perChild = array_count_values(array_map(fn (ForeignKey $foreignKey): string => $foreignKey->table, $incoming));
            foreach ($incoming as $foreignKey) {
                $child = $targets[$entry->connection.'|'.$foreignKey->table];
                $name = $child->field.'Collection';
                if ($perChild[$foreignKey->table] > 1 || isset($used[$name])) {
                    $name .= 'By'.Str::studly($foreignKey->column);
                }
                if (isset($used[$name]) || ! TableEntry::isName($name)) {
                    continue;
                }
                $used[$name] = true;
                $fields[] = "  {$name}{$this->collectionArguments($child)}: {$child->type}Connection! "
                    .$this->directive('many', $child, $foreignKey->column, $foreignKey->foreignColumn);
            }

            $relations[$entry->table->name] = $fields;
        }

        return $relations;
    }

    /**
     * Object, connection, filter, order and input types of one table.
     *
     * @param  list<string>  $relations
     */
    private function tableTypes(TableEntry $entry, array $relations): string
    {
        $fields = [];
        foreach ($entry->rowColumns() as $column) {
            $fields[] = $column->isArray()
                ? "  {$column->name}: [{$this->typeOf($column)}] ".$this->directive('list')
                : "  {$column->name}: {$this->typeOf($column)}";
        }
        if ($fields === [] && $relations === []) {
            $fields[] = '  _empty: Boolean';
        }

        $blocks = [
            '"Row of `'.$entry->table->name."`, as the Data API returns it.\"\ntype {$entry->type} {\n".implode("\n", [...$fields, ...$relations])."\n}",
            <<<GRAPHQL
                type {$entry->type}Connection {
                  nodes: [{$entry->type}!]!
                  "Number of rows matching the filter; counted only when selected."
                  totalCount: Int!
                  pageInfo: PageInfo!
                }

                type {$entry->type}MutationResponse {
                  affectedCount: Int!
                  records: [{$entry->type}!]!
                }
                GRAPHQL,
        ];

        $filters = array_map(
            fn (Column $column): string => "  {$column->name}: {$this->filterOf($column)}",
            $entry->filterableColumns(),
        );
        if ($filters !== []) {
            $blocks[] = "input {$entry->type}Filter {\n".implode("\n", $filters)
                ."\n  and: [{$entry->type}Filter!]\n  or: [{$entry->type}Filter!]\n  not: {$entry->type}Filter\n}";
        }

        $orders = array_map(fn (Column $column): string => "  {$column->name}: OrderByDirection", $entry->sortableColumns());
        if ($orders !== []) {
            $blocks[] = "input {$entry->type}OrderBy {\n".implode("\n", $orders)."\n}";
        }

        $inputs = array_map(function (Column $column): string {
            $type = $this->typeOf($column);

            return "  {$column->name}: ".($column->isArray() ? "[{$type}]" : $type);
        }, $entry->writableColumns());
        if ($inputs !== []) {
            $blocks[] = "input {$entry->type}InsertInput {\n".implode("\n", $inputs)."\n}";
            $blocks[] = "input {$entry->type}UpdateInput {\n".implode("\n", $inputs)."\n}";
        }

        return implode("\n\n", $blocks);
    }

    /**
     * @return list<string>
     */
    private function queryFields(TableEntry $entry): array
    {
        $fields = [
            "  {$entry->field}Collection{$this->collectionArguments($entry)}: {$entry->type}Connection! ".$this->directive('collection', $entry),
        ];

        $primaryKey = $entry->primaryKey();
        if ($primaryKey !== null && ! $primaryKey->isArray()) {
            $fields[] = "  {$entry->field}ByPk({$primaryKey->name}: {$this->typeOf($primaryKey)}!): {$entry->type} "
                .$this->directive('find', $entry, $primaryKey->name);
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    private function mutationFields(TableEntry $entry): array
    {
        $response = "{$entry->type}MutationResponse!";
        $name = ucfirst($entry->field);
        $writable = $entry->writableColumns() !== [];
        $filterable = $entry->filterableColumns() !== [];

        $fields = [];
        if ($writable) {
            $fields[] = "  insertInto{$name}Collection(objects: [{$entry->type}InsertInput!]!): {$response} ".$this->directive('insert', $entry);
        }
        if ($writable && $filterable) {
            $fields[] = "  \"Updates the rows matching `filter`; fails when more than `atMost` rows match.\"\n"
                ."  update{$name}Collection(set: {$entry->type}UpdateInput!, filter: {$entry->type}Filter!, atMost: Int! = 1): {$response} "
                .$this->directive('update', $entry);
        }
        if ($filterable) {
            $fields[] = "  \"Deletes the rows matching `filter`; fails when more than `atMost` rows match.\"\n"
                ."  deleteFrom{$name}Collection(filter: {$entry->type}Filter!, atMost: Int! = 1): {$response} "
                .$this->directive('delete', $entry);
        }

        return $fields;
    }

    private function collectionArguments(TableEntry $entry): string
    {
        $arguments = [];
        if ($entry->filterableColumns() !== []) {
            $arguments[] = "filter: {$entry->type}Filter";
        }
        if ($entry->sortableColumns() !== []) {
            $arguments[] = "orderBy: [{$entry->type}OrderBy!]";
        }
        $arguments[] = 'first: Int';
        $arguments[] = 'offset: Int';

        return '('.implode(', ', $arguments).')';
    }

    private function directive(string $action, ?TableEntry $entry = null, ?string $column = null, ?string $references = null): string
    {
        $arguments = ['action: '.self::quote($action)];
        if ($entry !== null) {
            $arguments[] = 'table: '.self::quote($entry->table->name);
        }
        if ($column !== null) {
            $arguments[] = 'column: '.self::quote($column);
        }
        if ($references !== null) {
            $arguments[] = 'references: '.self::quote($references);
        }

        return '@rest('.implode(', ', $arguments).')';
    }

    /**
     * GraphQL type of one value of the column (of one element for an array).
     * Types without a counterpart travel as JSON, whatever their shape.
     */
    private function typeOf(Column $column): string
    {
        if ($column->isEnum()) {
            return $this->enumOf($column);
        }

        return self::TYPES[$column->baseType()] ?? 'JSON';
    }

    /**
     * A PostgreSQL enum becomes a GraphQL enum when its labels are valid
     * GraphQL names, a String otherwise.
     */
    private function enumOf(Column $column): string
    {
        $key = $column->baseType();
        if (isset($this->enums[$key])) {
            return $this->enums[$key];
        }

        foreach ($column->enumValues as $label) {
            if (! TableEntry::isName($label) || in_array($label, ['true', 'false', 'null'], true)) {
                return $this->enums[$key] = 'String';
            }
        }

        $name = Str::studly(TableEntry::isName($key) ? $key : 'enum');
        while (isset($this->names[$name]) || isset($this->names[$name.'Filter'])) {
            $name .= 'Enum';
        }
        $this->names[$name] = true;
        $this->shared[$name] = "enum {$name} {\n  ".implode("\n  ", $column->enumValues)."\n}";

        return $this->enums[$key] = $name;
    }

    /**
     * Filter input of a column: the Data API's operators that make sense
     * for its type.
     */
    private function filterOf(Column $column): string
    {
        $type = $this->typeOf($column);
        if ($column->isArray() || $type === 'JSON') {
            return 'NullFilter';
        }

        $name = $type.'Filter';
        if (! isset($this->shared[$name])) {
            $this->names[$name] = true;
            $operators = ["eq: {$type}", "neq: {$type}"];
            if (in_array($type, self::ORDERED, true)) {
                array_push($operators, "gt: {$type}", "gte: {$type}", "lt: {$type}", "lte: {$type}");
            }
            if ($type !== 'Boolean') {
                $operators[] = "in: [{$type}!]";
            }
            if ($type === 'String') {
                array_push($operators, '"SQL LIKE pattern: `%` (or `*`) matches any text."', 'like: String', 'ilike: String');
            }
            $operators[] = 'is: FilterIs';
            $this->shared[$name] = "input {$name} {\n  ".implode("\n  ", $operators)."\n}";
        }

        return $name;
    }

    private static function quote(string $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
