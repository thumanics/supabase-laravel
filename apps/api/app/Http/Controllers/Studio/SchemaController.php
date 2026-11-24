<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Branches\BranchConnection;
use App\Http\Controllers\Controller;
use App\Services\Studio\Schema\SchemaDesigner;
use App\Services\Studio\Schema\SchemaDesignerException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Studio > Tables > Schema: the visual schema designer.
 *
 * - GET    /api/studio/schema                                         tables, columns, foreign keys
 * - POST   /api/studio/schema/tables                                  create a table (RLS enabled)
 * - POST   /api/studio/schema/tables/{table}/columns                  add a column
 * - PATCH  /api/studio/schema/tables/{table}/columns/{column}         rename a column
 * - DELETE /api/studio/schema/tables/{table}/columns/{column}         drop a column
 * - POST   /api/studio/schema/tables/{table}/foreign-keys             add a foreign key
 * - DELETE /api/studio/schema/tables/{table}/foreign-keys/{name}      drop a foreign key
 *
 * Reading is always allowed to an administrator. A write needs config
 * studio.schema.allow_writes (STUDIO_SCHEMA_WRITES) and a recent
 * authentication, is never reachable with a token
 * (AccessTokenScopes::neverWithToken), is built by SchemaDesigner from
 * validated names and whitelisted types, and is written to the activity log.
 */
class SchemaController extends Controller
{
    public function __construct(private readonly SchemaDesigner $designer) {}

    public function index(): JsonResponse
    {
        return new JsonResponse([
            'data' => $this->designer->describe(),
            'meta' => [
                'writable' => $this->designer->writable(),
                'types' => array_keys(SchemaDesigner::TYPES),
                'primary_keys' => array_keys(SchemaDesigner::PRIMARY_KEYS),
                'default_expressions' => array_map(static fn (array $expression): array => $expression[1], SchemaDesigner::DEFAULT_EXPRESSIONS),
                'on_delete' => array_keys(SchemaDesigner::ON_DELETE),
            ],
        ]);
    }

    public function storeTable(Request $request): JsonResponse
    {
        return $this->change($request, 'schema.table_created', 201, [
            'name' => ['required', 'string', $this->identifier()],
            'primary_key' => ['required', Rule::in(array_keys(SchemaDesigner::PRIMARY_KEYS))],
            'created_at' => ['sometimes', 'boolean'],
            'columns' => ['sometimes', 'array', 'max:'.(int) config('studio.schema.max_columns', 60)],
            ...$this->columnRules('columns.*.'),
        ], fn (array $input): array => $this->designer->createTable($input));
    }

    public function storeColumn(Request $request, string $table): JsonResponse
    {
        return $this->change($request, 'schema.column_added', 201, $this->columnRules(), fn (array $input): array => $this->designer->addColumn($table, $input));
    }

    public function renameColumn(Request $request, string $table, string $column): JsonResponse
    {
        return $this->change($request, 'schema.column_renamed', 200, [
            'name' => ['required', 'string', $this->identifier()],
            'cascade' => ['sometimes', 'boolean'],
        ], fn (array $input): array => $this->designer->renameColumn($table, $column, (string) $input['name'], (bool) ($input['cascade'] ?? false)));
    }

    public function destroyColumn(Request $request, string $table, string $column): JsonResponse
    {
        return $this->change($request, 'schema.column_dropped', 200, [
            'cascade' => ['sometimes', 'boolean'],
        ], fn (array $input): array => $this->designer->dropColumn($table, $column, (bool) ($input['cascade'] ?? false)));
    }

    public function storeForeignKey(Request $request, string $table): JsonResponse
    {
        return $this->change($request, 'schema.relation_added', 201, [
            'column' => ['required', 'string', $this->identifier()],
            'foreign_table' => ['required', 'string', $this->identifier()],
            'foreign_column' => ['required', 'string', $this->identifier()],
            'on_delete' => ['required', Rule::in(array_keys(SchemaDesigner::ON_DELETE))],
        ], fn (array $input): array => $this->designer->addForeignKey(
            $table,
            (string) $input['column'],
            (string) $input['foreign_table'],
            (string) $input['foreign_column'],
            (string) $input['on_delete'],
        ));
    }

    public function destroyForeignKey(Request $request, string $table, string $constraint): JsonResponse
    {
        return $this->change($request, 'schema.relation_dropped', 200, [], fn (): array => $this->designer->dropForeignKey($table, $constraint));
    }

    private function identifier(): string
    {
        return 'regex:'.SchemaDesigner::IDENTIFIER;
    }

    /**
     * @return array<string, mixed>
     */
    private function columnRules(string $prefix = ''): array
    {
        return [
            $prefix.'name' => ['required', 'string', $this->identifier()],
            $prefix.'type' => ['required', Rule::in(array_keys(SchemaDesigner::TYPES))],
            $prefix.'nullable' => ['sometimes', 'boolean'],
            $prefix.'default' => ['sometimes', 'nullable', 'array:kind,value'],
            $prefix.'default.kind' => ['required_with:'.$prefix.'default', Rule::in(['expression', 'literal'])],
            $prefix.'default.value' => ['required_with:'.$prefix.'default', 'string', 'max:255'],
        ];
    }

    /**
     * Runs one change, logs it, and answers with the statements that ran.
     * The switch is read before anything of the request is.
     *
     * @param  array<string, mixed>  $rules
     * @param  Closure(array<string, mixed>): list<string>  $change
     */
    private function change(Request $request, string $event, int $status, array $rules, Closure $change): JsonResponse
    {
        if (! $this->designer->writable()) {
            return new JsonResponse(['message' => __('studio.schema_writes_disabled')], 403);
        }

        $input = $request->validate($rules);

        try {
            $statements = $change($input);
        } catch (SchemaDesignerException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], $exception->status);
        }

        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties(['statement' => Str::limit(implode('; ', $statements), 2000), 'ip' => $request->ip(), 'branch' => app(BranchConnection::class)->branch()?->name])
            ->log('studio schema');

        return new JsonResponse(['data' => ['statements' => $statements]], $status);
    }
}
