<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\OpenApi\OpenApiGenerator;
use SupabaseLaravel\Rest\Rpc\FunctionDefinition;
use SupabaseLaravel\Rest\Rpc\FunctionRegistry;
use SupabaseLaravel\Rest\Schema\ExposedSchema;
use SupabaseLaravel\Rest\Schema\ExposedTable;

/**
 * Studio > API docs (administrators, read only).
 *
 * - GET /api/studio/api-docs   the resources of /rest/v1: every exposed table
 *   with its columns, every declared SQL function with its arguments
 *
 * The columns come from the OpenAPI document the REST package generates
 * (OpenApiGenerator, `php artisan rest:openapi`): this screen describes what
 * the API really serves, whatever the policies (an administrator sees the
 * whole catalogue). The examples are written by the screen, with the URL the
 * request was made on.
 */
class ApiDocsController extends Controller
{
    private const OPERATIONS = ['get' => 'select', 'post' => 'insert', 'patch' => 'update', 'delete' => 'delete'];

    public function __construct(
        private readonly ExposedSchema $schema,
        private readonly OpenApiGenerator $openApi,
        private readonly FunctionRegistry $functions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $base = $request->getSchemeAndHttpHost();
        $rest = $base.'/'.trim((string) config('rest.prefix', 'rest/v1'), '/');
        $tables = $this->schema->tables();
        $document = $this->openApi->generate($tables, $rest, (string) config('app.name', 'Laravel').' Data API');

        $resources = array_map(fn (ExposedTable $table): array => $this->table($table, $document), $tables);
        foreach ($this->functions->all() as $function) {
            $resources[] = $this->function($function);
        }

        return new JsonResponse(['data' => [
            'resources' => $resources,
            'meta' => [
                'api_url' => $base,
                'rest_url' => $rest,
                'openapi_enabled' => config('rest.openapi_mode', 'follow-privileges') === 'follow-privileges',
                'schema' => (string) (config('rest.schemas')[0] ?? 'public'),
            ],
        ]]);
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private function table(ExposedTable $table, array $document): array
    {
        $properties = (array) data_get($document, ['components', 'schemas', $table->name, 'properties'], []);
        $path = (array) data_get($document, ['paths', '/'.$table->name], []);

        $columns = [];
        foreach ($table->columns as $column) {
            $property = (array) ($properties[$column->name] ?? []);
            $writable = in_array($column->name, $table->writable, true) && ! $column->generated;
            $columns[] = [
                'name' => $column->name,
                'type' => (string) ($property['format'] ?? $column->udtName),
                'nullable' => $column->nullable,
                'default' => $column->default,
                'description' => isset($property['description']) ? (string) $property['description'] : null,
                'primary_key' => $column->primaryKey,
                'generated' => $column->generated,
                'readable' => in_array($column->name, $table->readable, true),
                'writable' => $writable,
                'required' => $writable && ! $column->isOptionalOnInsert(),
            ];
        }

        $operations = [];
        foreach (self::OPERATIONS as $method => $operation) {
            if (isset($path[$method])) {
                $operations[] = $operation;
            }
        }

        return [
            'kind' => 'table',
            'name' => $table->name,
            'table' => $table->table,
            'public' => $table->public,
            'primary_key' => $table->primaryKey(),
            'operations' => $operations,
            'columns' => $columns,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function function(FunctionDefinition $function): array
    {
        $required = $function->required();
        $arguments = [];
        foreach ($function->arguments as $name => $type) {
            $arguments[] = ['name' => $name, 'type' => $type, 'required' => in_array($name, $required, true)];
        }

        return [
            'kind' => 'rpc',
            'name' => $function->name,
            'public' => $function->public,
            'returns' => $function->returns,
            'volatility' => $function->volatility,
            'read_only' => $function->isReadOnly(),
            'arguments' => $arguments,
            'columns' => array_map(fn (string $column): array => ['name' => $column], $function->columns),
        ];
    }
}
