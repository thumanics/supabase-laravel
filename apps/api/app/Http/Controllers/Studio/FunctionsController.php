<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\StoreFunctionRequest;
use App\Services\Studio\Database\StatementRunner;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Studio > Database > Functions: the functions and procedures the
 * database holds in the schemas that are not the platform's own.
 *
 * - GET    /api/studio/functions          the list
 * - GET    /api/studio/functions/{id}     one function with its definition
 * - POST   /api/studio/functions          run a CREATE [OR REPLACE] FUNCTION|PROCEDURE
 * - DELETE /api/studio/functions/{id}     DROP it (never CASCADE)
 *
 * Functions that belong to an extension are not listed. Reading is always
 * allowed to an administrator; writing needs
 * config studio.database_objects.functions.allow_writes
 * (STUDIO_FUNCTION_WRITES) and a recent authentication, and goes through
 * the guarded path of the SQL editor in write mode (one statement, a
 * statement timeout, the activity log).
 */
class FunctionsController extends Controller
{
    private const VOLATILITY = ['i' => 'immutable', 's' => 'stable', 'v' => 'volatile'];

    public function __construct(private readonly StatementRunner $runner) {}

    public function index(): JsonResponse
    {
        $rows = $this->runner->connection()->select($this->query(), $this->bindings());

        return new JsonResponse([
            'data' => array_map($this->present(...), $rows),
            'meta' => ['writable' => $this->writable()],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $row = $this->find($id);

        if ($row === null) {
            return new JsonResponse(['message' => __('studio.function_unknown')], 404);
        }

        return new JsonResponse(['data' => $this->present($row) + ['definition' => $row->definition]]);
    }

    public function store(StoreFunctionRequest $request): JsonResponse
    {
        if (! $this->writable()) {
            return $this->disabled();
        }

        return $this->runner->run($request, $request->sql(), 'function.created', 'studio functions', 201, null, $this->guardSystemSchemas(...));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        if (! $this->writable()) {
            return $this->disabled();
        }

        $row = $this->find($id);

        if ($row === null) {
            return new JsonResponse(['message' => __('studio.function_unknown')], 404);
        }

        $sql = sprintf(
            'drop %s %s.%s(%s)',
            $row->kind === 'p' ? 'procedure' : 'function',
            StatementRunner::quote($row->schema),
            StatementRunner::quote($row->name),
            $row->identity_arguments,
        );

        return $this->runner->run($request, $sql, 'function.dropped', 'studio functions');
    }

    /**
     * The text of the statement cannot tell which schema it writes to (comments,
     * quoting, search_path), the catalog can: the functions of the system schemas
     * are noted before the statement and compared after it, so a created or
     * replaced one is seen whatever way it was spelled.
     *
     * @return Closure(): ?string
     */
    private function guardSystemSchemas(Connection $connection): Closure
    {
        $snapshot = fn (): array => collect($connection->select($this->systemFunctionsQuery(), $this->bindings()))
            ->mapWithKeys(static fn (object $row): array => [(string) $row->id => (string) $row->version])
            ->all();
        $before = $snapshot();

        return static fn (): ?string => $snapshot() === $before ? null : __('studio.function_schema');
    }

    private function systemFunctionsQuery(): string
    {
        $marks = implode(', ', array_fill(0, max(1, count($this->bindings())), '?'));

        return <<<SQL
            select p.oid::bigint as id, p.xmin::text as version
            from pg_proc p
            join pg_namespace n on n.oid = p.pronamespace
            where n.nspname like 'pg\_%' or n.nspname in ({$marks})
            SQL;
    }

    private function writable(): bool
    {
        return (bool) config('studio.database_objects.functions.allow_writes');
    }

    private function disabled(): JsonResponse
    {
        return new JsonResponse(['message' => __('studio.function_writes_disabled')], 403);
    }

    private function find(int $id): ?object
    {
        $rows = $this->runner->connection()->select($this->query('and p.oid = ?'), [...$this->bindings(), $id]);

        return $rows[0] ?? null;
    }

    /**
     * @return list<string>
     */
    private function bindings(): array
    {
        return $this->runner->systemSchemas();
    }

    private function query(string $extra = ''): string
    {
        $marks = implode(', ', array_fill(0, max(1, count($this->bindings())), '?'));

        return <<<SQL
            select p.oid::bigint as id, n.nspname as schema, p.proname as name, p.prokind as kind,
                   pg_get_function_arguments(p.oid) as arguments,
                   pg_get_function_identity_arguments(p.oid) as identity_arguments,
                   pg_get_function_result(p.oid) as return_type,
                   l.lanname as language, p.prosecdef as security_definer, p.provolatile as volatility,
                   case when p.prokind in ('f', 'p') then pg_get_functiondef(p.oid) end as definition
            from pg_proc p
            join pg_namespace n on n.oid = p.pronamespace
            join pg_language l on l.oid = p.prolang
            where p.prokind in ('f', 'p')
              and n.nspname not like 'pg\\_%'
              and n.nspname not in ({$marks})
              and not exists (select 1 from pg_depend d where d.classid = 'pg_proc'::regclass and d.objid = p.oid and d.deptype = 'e')
              {$extra}
            order by n.nspname, p.proname, p.oid
            SQL;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'schema' => $row->schema,
            'name' => $row->name,
            'kind' => $row->kind === 'p' ? 'procedure' : 'function',
            'arguments' => $row->arguments,
            'return_type' => $row->return_type,
            'language' => $row->language,
            'security_definer' => (bool) $row->security_definer,
            'volatility' => self::VOLATILITY[$row->volatility] ?? $row->volatility,
        ];
    }
}
