<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\OpenApi;

use SupabaseLaravel\Rest\Query\Condition;
use SupabaseLaravel\Rest\Schema\Column;
use SupabaseLaravel\Rest\Schema\ExposedTable;
use SupabaseLaravel\Rest\Schema\TypeMap;

/**
 * OpenAPI 3.1 description of /rest/v1 for the given tables: one path per
 * table with the operations this package really serves (GET/HEAD, POST with
 * upsert, PATCH, DELETE), the PostgREST parameters it understands, one
 * schema per table for rows, inserts and updates, and the PostgREST error
 * format.
 *
 * Source: PostgREST's OpenAPI support (root endpoint, one path and one
 * definition per table, `format` carrying the PostgreSQL type, row filters
 * as query parameters), https://docs.postgrest.org/en/stable/references/api/openapi.html.
 * PostgREST emits Swagger 2.0; this document is OpenAPI 3.1 (nullable
 * columns are `type: [..., "null"]`).
 */
class OpenApiGenerator
{
    public const MEDIA_TYPE = 'application/openapi+json';

    private const OBJECT_MEDIA_TYPE = 'application/vnd.pgrst.object+json';

    /**
     * @param  list<ExposedTable>  $tables
     * @return array<string, mixed>
     */
    public function generate(array $tables, string $serverUrl, string $title): array
    {
        $paths = ['/' => $this->rootPath()];
        $schemas = [];

        foreach ($tables as $table) {
            $paths['/'.$table->name] = $this->tablePath($table);
            $schemas[$table->name] = $this->rowSchema($table);
            $schemas[$table->name.'.insert'] = $this->writeSchema($table, insert: true);
            $schemas[$table->name.'.update'] = $this->writeSchema($table, insert: false);
        }
        $schemas['Error'] = $this->errorSchema();

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => $title,
                'version' => '1.0.0',
                'description' => 'Data API in the PostgREST dialect spoken by supabase-js. Only the tables registered in config/rest.php are described; errors use the PostgREST shape {code, details, hint, message}.',
            ],
            'servers' => [['url' => rtrim($serverUrl, '/')]],
            'security' => [['bearerAuth' => []], ['sessionCookie' => []]],
            'tags' => array_map(fn (ExposedTable $table): array => ['name' => $table->name], $tables),
            'paths' => $paths,
            'components' => [
                'schemas' => $schemas,
                'parameters' => $this->sharedParameters(),
                'responses' => $this->errorResponses(),
                'headers' => [
                    'contentRange' => [
                        'description' => 'Rows returned and total, e.g. 0-9/42 (total * without Prefer: count)',
                        'schema' => ['type' => 'string'],
                    ],
                ],
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'bearerFormat' => 'JWT',
                        'description' => 'Short-lived access token issued by the auth package (mobile, external APIs).',
                    ],
                    'sessionCookie' => [
                        'type' => 'apiKey',
                        'in' => 'cookie',
                        'name' => (string) config('session.cookie', 'laravel_session'),
                        'description' => 'Session cookie of the web app (Sanctum); writes also need the X-XSRF-TOKEN header.',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rootPath(): array
    {
        return [
            'get' => [
                'tags' => ['Introspection'],
                'operationId' => 'openapi',
                'summary' => 'This document, limited to the tables the caller may list',
                'security' => $this->optionalSecurity(),
                'responses' => [
                    '200' => [
                        'description' => 'OpenAPI description',
                        'content' => [self::MEDIA_TYPE => ['schema' => ['type' => 'object']]],
                    ],
                    '404' => ['$ref' => '#/components/responses/NotFound'],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tablePath(ExposedTable $table): array
    {
        $row = ['$ref' => '#/components/schemas/'.$table->name];
        $rows = ['type' => 'array', 'items' => $row];
        $filters = $this->filterParameters($table);
        $select = ['$ref' => '#/components/parameters/select'];
        $representation = [
            'description' => 'Written rows (Prefer: return=representation)',
            'content' => ['application/json' => ['schema' => $rows]],
        ];

        $read = [
            'tags' => [$table->name],
            'operationId' => $table->name.'.select',
            'summary' => "Read rows of {$table->name} (HEAD: headers only, e.g. the count)",
            'parameters' => [
                $select,
                ...$filters,
                $this->orderParameter($table),
                ['$ref' => '#/components/parameters/limit'],
                ['$ref' => '#/components/parameters/offset'],
                ['$ref' => '#/components/parameters/range'],
                ['$ref' => '#/components/parameters/preferCount'],
            ],
            'responses' => [
                '200' => [
                    'description' => 'Rows (an object with Accept: '.self::OBJECT_MEDIA_TYPE.')',
                    'headers' => ['Content-Range' => ['$ref' => '#/components/headers/contentRange']],
                    'content' => [
                        'application/json' => ['schema' => $rows],
                        self::OBJECT_MEDIA_TYPE => ['schema' => $row],
                    ],
                ],
                '206' => [
                    'description' => 'Partial content: a page of the rows (with Prefer: count=exact)',
                    'headers' => ['Content-Range' => ['$ref' => '#/components/headers/contentRange']],
                    'content' => ['application/json' => ['schema' => $rows]],
                ],
            ] + $this->errors([400, 401, 403, 406, 416]),
        ];
        if ($table->public) {
            $read['security'] = $this->optionalSecurity();
        }

        return [
            'get' => $read,
            'post' => [
                'tags' => [$table->name],
                'operationId' => $table->name.'.insert',
                'summary' => "Insert (or upsert) rows into {$table->name}",
                'parameters' => [
                    $select,
                    ['$ref' => '#/components/parameters/columns'],
                    ['$ref' => '#/components/parameters/on_conflict'],
                    ['$ref' => '#/components/parameters/preferInsert'],
                ],
                'requestBody' => [
                    'required' => true,
                    'content' => ['application/json' => ['schema' => [
                        'oneOf' => [
                            ['$ref' => '#/components/schemas/'.$table->name.'.insert'],
                            ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/'.$table->name.'.insert']],
                        ],
                    ]]],
                ],
                'responses' => [
                    '201' => ['description' => 'Created; the rows are returned with Prefer: return=representation'] + $representation,
                ] + $this->errors([400, 401, 403, 409, 422]),
            ],
            'patch' => [
                'tags' => [$table->name],
                'operationId' => $table->name.'.update',
                'summary' => "Update the rows of {$table->name} matching the filters (at least one filter)",
                'parameters' => [$select, ...$filters, ['$ref' => '#/components/parameters/preferWrite']],
                'requestBody' => [
                    'required' => true,
                    'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/'.$table->name.'.update']]],
                ],
                'responses' => [
                    '200' => $representation,
                    '204' => ['description' => 'Updated (Prefer: return=minimal)'],
                ] + $this->errors([400, 401, 403, 409, 422]),
            ],
            'delete' => [
                'tags' => [$table->name],
                'operationId' => $table->name.'.delete',
                'summary' => "Delete the rows of {$table->name} matching the filters (at least one filter)",
                'parameters' => [$select, ...$filters, ['$ref' => '#/components/parameters/preferWrite']],
                'responses' => [
                    '200' => ['description' => 'Deleted rows (Prefer: return=representation)'] + $representation,
                    '204' => ['description' => 'Deleted (Prefer: return=minimal)'],
                ] + $this->errors([400, 401, 403, 409]),
            ],
        ];
    }

    /**
     * One query parameter per filterable column, plus the logic groups.
     *
     * @return list<array<string, mixed>>
     */
    private function filterParameters(ExposedTable $table): array
    {
        $parameters = array_map(fn (Column $column): array => [
            'name' => $column->name,
            'in' => 'query',
            'required' => false,
            'description' => 'Row filter: '.implode('|', Condition::OPERATORS).'.<value>, negated with not.; e.g. eq.1, in.(1,2), is.null',
            'schema' => ['type' => 'string'],
        ], $table->filterableColumns());

        $parameters[] = ['$ref' => '#/components/parameters/or'];
        $parameters[] = ['$ref' => '#/components/parameters/and'];

        return $parameters;
    }

    /**
     * @return array<string, mixed>
     */
    private function orderParameter(ExposedTable $table): array
    {
        $sortable = $table->sortable === [] ? 'none' : implode(', ', $table->sortable);

        return [
            'name' => 'order',
            'in' => 'query',
            'required' => false,
            'description' => "Ordering: col[.asc|.desc][.nullsfirst|.nullslast], comma separated. Sortable columns: {$sortable}.",
            'schema' => ['type' => 'string'],
        ];
    }

    /**
     * The row as returned. No `required`: `select=` narrows the columns.
     *
     * @return array<string, mixed>
     */
    private function rowSchema(ExposedTable $table): array
    {
        $properties = [];
        foreach ($table->rowColumns() as $column) {
            $properties[$column->name] = $this->property($column) + ($column->generated ? ['readOnly' => true] : []);
        }

        return ['type' => 'object', 'properties' => $this->object($properties)];
    }

    /**
     * Body of an insert (required: non-null columns without default) or of
     * an update (nothing required). Generated columns cannot be written. A
     * primary key the model does not mass-assign stays in both, described
     * as what it is: the key an upsert matches on, ignored otherwise.
     *
     * @return array<string, mixed>
     */
    private function writeSchema(ExposedTable $table, bool $insert): array
    {
        $properties = [];
        $required = [];
        foreach ($table->writableColumns() as $column) {
            if ($column->generated) {
                continue;
            }
            $properties[$column->name] = $this->property($column, $table->isUpsertOnly($column)
                ? ($insert
                    ? 'Primary key, not mass-assignable: only matches the existing row of an upsert (Prefer: resolution, on_conflict); a plain insert ignores it.'
                    : 'Primary key, not mass-assignable: an update ignores it (rows are targeted by the filters).')
                : null);
            if ($insert && ! $column->isOptionalOnInsert()) {
                $required[] = $column->name;
            }
        }

        $schema = ['type' => 'object', 'properties' => $this->object($properties)];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function property(Column $column, ?string $description = null): array
    {
        $schema = TypeMap::jsonSchema($column);
        if ($description !== null) {
            $schema['description'] = $description;
        } elseif ($column->primaryKey) {
            $schema['description'] = 'Primary key.';
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function errorSchema(): array
    {
        return [
            'type' => 'object',
            'description' => 'PostgREST error: PGRSTxxx for API errors, a SQLSTATE for database errors (42501 permission denied...), PTxxx for a bare HTTP status.',
            'required' => ['code', 'details', 'hint', 'message'],
            'properties' => [
                'code' => ['type' => 'string'],
                'details' => ['type' => ['string', 'null']],
                'hint' => ['type' => ['string', 'null']],
                'message' => ['type' => 'string'],
            ],
        ];
    }

    /**
     * @param  list<int>  $statuses
     * @return array<int, array<string, string>>
     */
    private function errors(array $statuses): array
    {
        $names = $this->errorNames();
        $responses = [];
        foreach ($statuses as $status) {
            $responses[$status] = ['$ref' => '#/components/responses/'.$names[$status]];
        }

        return $responses;
    }

    /**
     * @return array<int, string>
     */
    private function errorNames(): array
    {
        return [
            400 => 'BadRequest',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'NotFound',
            406 => 'NotAcceptable',
            409 => 'Conflict',
            416 => 'RangeNotSatisfiable',
            422 => 'UnprocessableEntity',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function errorResponses(): array
    {
        $descriptions = [
            400 => 'Invalid request: unknown column or operator (42703, PGRST100), invalid body (PGRST102), unfiltered update/delete (21000), max-affected exceeded (PGRST124)',
            401 => 'Not authenticated (PGRST302), or anonymous caller denied by the policy (42501)',
            403 => 'Denied by the policy or by row level security (42501)',
            404 => 'Unknown or unexposed table (PGRST205)',
            406 => 'One object requested, zero or several rows found (PGRST116)',
            409 => 'Unique or foreign key violation (23505, 23503)',
            416 => 'Requested range not satisfiable (PGRST103)',
            422 => 'Validation failed (PT422, details per field)',
        ];

        $responses = [];
        foreach ($this->errorNames() as $status => $name) {
            $responses[$name] = [
                'description' => $descriptions[$status],
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]],
            ];
        }

        return $responses;
    }

    /**
     * @return array<string, mixed>
     */
    private function sharedParameters(): array
    {
        $query = fn (string $name, string $description, array $schema = ['type' => 'string']): array => [
            'name' => $name,
            'in' => 'query',
            'required' => false,
            'description' => $description,
            'schema' => $schema,
        ];
        $prefer = fn (string $description, array $examples): array => [
            'name' => 'Prefer',
            'in' => 'header',
            'required' => false,
            'description' => $description,
            'schema' => ['type' => 'string', 'examples' => $examples],
        ];

        return [
            'select' => $query('select', 'Columns and embedded relations: id,alias:col,*,relation(col,sub(*))'),
            'or' => $query('or', 'Logic group: (col.op.value,and(col.op.value,...)); not.or / not.and negate'),
            'and' => $query('and', 'Logic group: (col.op.value,or(col.op.value,...))'),
            'limit' => $query('limit', 'Maximum number of rows (capped by the max_rows setting and the controller\'s maxLimit)', ['type' => 'integer', 'minimum' => 0]),
            'offset' => $query('offset', 'Rows to skip', ['type' => 'integer', 'minimum' => 0]),
            'columns' => $query('columns', 'Columns taken from the body (others are ignored), comma separated'),
            'on_conflict' => $query('on_conflict', 'Upsert: columns of the unique constraint (default: primary key), with Prefer: resolution=...'),
            'range' => [
                'name' => 'Range',
                'in' => 'header',
                'required' => false,
                'description' => 'Rows from-to, 0-based and inclusive (e.g. 0-9)',
                'schema' => ['type' => 'string', 'pattern' => '^\d+-\d*$'],
            ],
            'preferCount' => $prefer('count=exact|planned|estimated: total in Content-Range', ['count=exact']),
            'preferInsert' => $prefer(
                'return=minimal|representation, resolution=merge-duplicates|ignore-duplicates (upsert), max-affected=N',
                ['return=representation', 'return=representation,resolution=merge-duplicates'],
            ),
            'preferWrite' => $prefer('return=minimal|representation, max-affected=N', ['return=representation', 'max-affected=1']),
        ];
    }

    /**
     * Anonymous access allowed, credentials used when present.
     *
     * @return list<array<string, list<string>>|object>
     */
    private function optionalSecurity(): array
    {
        return [(object) [], ['bearerAuth' => []], ['sessionCookie' => []]];
    }

    /**
     * An empty `properties` must stay a JSON object, not `[]`.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>|object
     */
    private function object(array $properties): array|object
    {
        return $properties === [] ? (object) [] : $properties;
    }
}
