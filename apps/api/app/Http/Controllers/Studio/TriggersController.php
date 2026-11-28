<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\StoreTriggerRequest;
use App\Services\Studio\Database\StatementRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Studio > Database > Triggers: the triggers of the tables that are not the
 * platform's own (the internal ones of foreign keys are never listed).
 *
 * - GET    /api/studio/triggers                    triggers, plus the tables and trigger functions to pick
 * - POST   /api/studio/triggers                    create one: table, events, timing, function
 * - PUT    /api/studio/triggers/{id}/enabled       enable / disable
 * - DELETE /api/studio/triggers/{id}               drop it
 *
 * Reading is always allowed to an administrator; writing needs
 * config studio.database_objects.triggers.allow_writes (STUDIO_TRIGGER_WRITES)
 * and a recent authentication. A trigger is designated by its catalog id;
 * its table and name come from the catalog and are quoted.
 */
class TriggersController extends Controller
{
    private const EVENTS = ['insert' => 4, 'delete' => 8, 'update' => 16, 'truncate' => 32];

    public function __construct(private readonly StatementRunner $runner) {}

    public function index(): JsonResponse
    {
        $rows = $this->runner->connection()->select($this->query(), $this->system());

        return new JsonResponse([
            'data' => array_map($this->present(...), $rows),
            'meta' => [
                'writable' => $this->writable(),
                'tables' => $this->tables(),
                'functions' => $this->triggerFunctions(),
            ],
        ]);
    }

    public function store(StoreTriggerRequest $request): JsonResponse
    {
        if (! $this->writable()) {
            return $this->disabled();
        }

        $schema = $request->string('schema')->toString();
        $table = $request->string('table')->toString();
        $functionSchema = $request->string('function_schema')->toString();
        $function = $request->string('function')->toString();

        if (! in_array(['schema' => $schema, 'table' => $table], $this->tables(), true)) {
            return new JsonResponse(['message' => __('studio.trigger_table_unknown')], 404);
        }

        if (! in_array(['schema' => $functionSchema, 'name' => $function], $this->triggerFunctions(), true)) {
            return new JsonResponse(['message' => __('studio.trigger_function_unknown')], 404);
        }

        $timing = $request->string('timing')->toString();
        $orientation = $request->string('orientation', 'row')->toString();

        if ($timing === 'instead of' || $request->events() === ['truncate']) {
            $orientation = $timing === 'instead of' ? 'row' : 'statement';
        }

        $sql = sprintf(
            'create trigger %s %s %s on %s.%s for each %s execute function %s.%s()',
            StatementRunner::quote($request->string('name')->toString()),
            $timing,
            implode(' or ', $request->events()),
            StatementRunner::quote($schema),
            StatementRunner::quote($table),
            $orientation,
            StatementRunner::quote($functionSchema),
            StatementRunner::quote($function),
        );

        return $this->runner->run($request, $sql, 'trigger.created', 'studio triggers', 201);
    }

    public function enabled(Request $request, int $id): JsonResponse
    {
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        if (! $this->writable()) {
            return $this->disabled();
        }

        $row = $this->find($id);

        if ($row === null) {
            return new JsonResponse(['message' => __('studio.trigger_unknown')], 404);
        }

        $sql = sprintf(
            'alter table %s.%s %s trigger %s',
            StatementRunner::quote($row->schema),
            StatementRunner::quote($row->table),
            $enabled ? 'enable' : 'disable',
            StatementRunner::quote($row->name),
        );

        return $this->runner->run($request, $sql, $enabled ? 'trigger.enabled' : 'trigger.disabled', 'studio triggers');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        if (! $this->writable()) {
            return $this->disabled();
        }

        $row = $this->find($id);

        if ($row === null) {
            return new JsonResponse(['message' => __('studio.trigger_unknown')], 404);
        }

        $sql = sprintf(
            'drop trigger %s on %s.%s',
            StatementRunner::quote($row->name),
            StatementRunner::quote($row->schema),
            StatementRunner::quote($row->table),
        );

        return $this->runner->run($request, $sql, 'trigger.dropped', 'studio triggers');
    }

    private function writable(): bool
    {
        return (bool) config('studio.database_objects.triggers.allow_writes');
    }

    private function disabled(): JsonResponse
    {
        return new JsonResponse(['message' => __('studio.trigger_writes_disabled')], 403);
    }

    private function find(int $id): ?object
    {
        $rows = $this->runner->connection()->select($this->query('and t.oid = ?'), [...$this->system(), $id]);

        return $rows[0] ?? null;
    }

    /**
     * @return list<string>
     */
    private function system(): array
    {
        return $this->runner->systemSchemas();
    }

    private function marks(): string
    {
        return implode(', ', array_fill(0, max(1, count($this->system())), '?'));
    }

    private function query(string $extra = ''): string
    {
        $marks = $this->marks();

        return <<<SQL
            select t.oid::bigint as id, n.nspname as schema, c.relname as table, t.tgname as name, t.tgtype::int as type,
                   t.tgenabled as state, fn.nspname as function_schema, p.proname as function,
                   pg_get_triggerdef(t.oid) as definition
            from pg_trigger t
            join pg_class c on c.oid = t.tgrelid
            join pg_namespace n on n.oid = c.relnamespace
            join pg_proc p on p.oid = t.tgfoid
            join pg_namespace fn on fn.oid = p.pronamespace
            where not t.tgisinternal
              and n.nspname not like 'pg\\_%'
              and n.nspname not in ({$marks})
              {$extra}
            order by n.nspname, c.relname, t.tgname
            SQL;
    }

    /**
     * The tables a trigger may be created on.
     *
     * @return list<array{schema: string, table: string}>
     */
    private function tables(): array
    {
        $rows = $this->runner->connection()->select(<<<SQL
            select n.nspname as schema, c.relname as table
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            where c.relkind in ('r', 'p')
              and n.nspname not like 'pg\\_%'
              and n.nspname not in ({$this->marks()})
            order by 1, 2
            SQL, $this->system());

        return array_map(static fn (object $row): array => ['schema' => (string) $row->schema, 'table' => (string) $row->table], $rows);
    }

    /**
     * The functions that can serve as a trigger: no argument, returning `trigger`.
     *
     * @return list<array{schema: string, name: string}>
     */
    private function triggerFunctions(): array
    {
        $rows = $this->runner->connection()->select(<<<SQL
            select n.nspname as schema, p.proname as name
            from pg_proc p
            join pg_namespace n on n.oid = p.pronamespace
            where p.prokind = 'f' and p.prorettype = 'trigger'::regtype and p.pronargs = 0
              and n.nspname not like 'pg\\_%'
              and n.nspname not in ({$this->marks()})
              and not exists (select 1 from pg_depend d where d.classid = 'pg_proc'::regclass and d.objid = p.oid and d.deptype = 'e')
            order by 1, 2
            SQL, $this->system());

        return array_map(static fn (object $row): array => ['schema' => (string) $row->schema, 'name' => (string) $row->name], $rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        $type = (int) $row->type;
        $timing = ($type & 64) !== 0 ? 'instead of' : (($type & 2) !== 0 ? 'before' : 'after');

        return [
            'id' => (int) $row->id,
            'schema' => $row->schema,
            'table' => $row->table,
            'name' => $row->name,
            'timing' => $timing,
            'events' => array_keys(array_filter(self::EVENTS, static fn (int $bit): bool => ($type & $bit) !== 0)),
            'orientation' => ($type & 1) !== 0 ? 'row' : 'statement',
            'function' => $row->function_schema.'.'.$row->function,
            'enabled' => $row->state !== 'D',
            'state' => match ($row->state) {
                'D' => 'disabled',
                'R' => 'replica',
                'A' => 'always',
                default => 'enabled',
            },
            'definition' => $row->definition,
        ];
    }
}
