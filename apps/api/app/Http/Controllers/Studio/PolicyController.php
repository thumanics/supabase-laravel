<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Branches\BranchConnection;
use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\StorePolicyRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use SupabaseLaravel\Rls\Facades\Rls;
use Throwable;

/**
 * Studio > Row policies: the row level security of the tables of the
 * `public` schema, as PostgreSQL holds it.
 *
 * - GET    /api/studio/policies                      tables, RLS state, policies
 * - POST   /api/studio/policies                      create a policy
 * - DELETE /api/studio/policies/{table}/{policy}     drop a policy
 * - PUT    /api/studio/policies/{table}/rls          enable / disable RLS
 *
 * Reading is always allowed to an administrator. Writing changes who can
 * read or write what: it needs config studio.policies.allow_writes
 * (STUDIO_POLICY_WRITES), runs as ONE statement built by the policy builder
 * of packages/rls, and is written to the activity log.
 *
 * With a branch selected (`X-Branch`, App\Http\Middleware\UseStudioBranch)
 * everything here reads and writes the branch, never the main database.
 */
class PolicyController extends Controller
{
    public const IDENTIFIER = '/^[a-z_][a-z0-9_]{0,62}$/';

    public function __construct(private readonly BranchConnection $branch) {}

    public function index(): JsonResponse
    {
        $rows = $this->branch->connection()->select(<<<'SQL'
            select c.relname as "table",
                   c.relrowsecurity as rls,
                   c.relforcerowsecurity as forced,
                   coalesce(json_agg(json_build_object(
                       'name', p.polname,
                       'command', case p.polcmd when 'r' then 'select' when 'a' then 'insert' when 'w' then 'update' when 'd' then 'delete' else 'all' end,
                       'permissive', p.polpermissive,
                       'roles', (select coalesce(json_agg(r.rolname order by r.rolname), '["public"]'::json) from pg_roles r where r.oid = any(p.polroles)),
                       'using', pg_get_expr(p.polqual, p.polrelid),
                       'check', pg_get_expr(p.polwithcheck, p.polrelid)
                   ) order by p.polname) filter (where p.oid is not null), '[]'::json) as policies,
                   (select coalesce(json_agg(json_build_object('name', a.attname, 'type', format_type(a.atttypid, a.atttypmod)) order by a.attnum), '[]'::json)
                      from pg_attribute a where a.attrelid = c.oid and a.attnum > 0 and not a.attisdropped) as columns
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            left join pg_policy p on p.polrelid = c.oid
            where n.nspname = 'public' and c.relkind in ('r', 'p')
            group by c.oid, c.relname, c.relrowsecurity, c.relforcerowsecurity
            order by c.relname
            SQL);

        return new JsonResponse([
            'data' => array_map(static fn (object $row): array => [
                'table' => $row->table,
                'rls' => (bool) $row->rls,
                'forced' => (bool) $row->forced,
                'policies' => json_decode((string) $row->policies, true) ?: [],
                'columns' => json_decode((string) $row->columns, true) ?: [],
            ], $rows),
            'meta' => [
                'writable' => $this->writable(),
                'roles' => Rls::roleNames(),
                'commands' => StorePolicyRequest::COMMANDS,
            ],
        ]);
    }

    public function store(StorePolicyRequest $request): JsonResponse
    {
        if (($refusal = $this->refuseWrite($request->string('table')->toString())) !== null) {
            return $refusal;
        }

        $builder = Rls::policy($request->string('table')->toString(), $request->string('name')->toString())
            ->for($request->string('command')->toString())
            ->to($request->roles());

        if ($request->boolean('permissive', true) === false) {
            $builder->restrictive();
        }
        if (($using = $request->expression('using')) !== null) {
            $builder->using($using);
        }
        if (($check = $request->expression('check')) !== null) {
            $builder->withCheck($check);
        }

        return $this->run($request, $builder->toSql(), 'policy.created', 201);
    }

    public function destroy(Request $request, string $table, string $policy): JsonResponse
    {
        if (($refusal = $this->refuseWrite($table)) !== null) {
            return $refusal;
        }
        if (preg_match(self::IDENTIFIER, $policy) !== 1) {
            return new JsonResponse(['message' => __('studio.policy_unknown')], 404);
        }

        return $this->run($request, Rls::policy($table, $policy)->dropSql(null, false), 'policy.dropped', 200);
    }

    public function rls(Request $request, string $table): JsonResponse
    {
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        if (($refusal = $this->refuseWrite($table)) !== null) {
            return $refusal;
        }

        $sql = sprintf('alter table public."%s" %s row level security', $table, $enabled ? 'enable' : 'disable');

        return $this->run($request, $sql, $enabled ? 'rls.enabled' : 'rls.disabled', 200);
    }

    private function writable(): bool
    {
        return (bool) config('studio.policies.allow_writes');
    }

    /** The reason a write is refused (switch off, name that is not a table of `public`), if any. */
    private function refuseWrite(string $table): ?JsonResponse
    {
        if (! $this->writable()) {
            return new JsonResponse(['message' => __('studio.policy_writes_disabled')], 403);
        }

        $known = preg_match(self::IDENTIFIER, $table) === 1 && $this->branch->connection()->selectOne(
            "select 1 as found from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relkind in ('r', 'p') and c.relname = ?",
            [$table],
        ) !== null;

        return $known ? null : new JsonResponse(['message' => __('studio.policy_table_unknown')], 404);
    }

    /**
     * Runs one DDL statement (the extended protocol refuses several), then
     * logs it. A refusal of PostgreSQL comes back as a 422 with its message.
     */
    private function run(Request $request, string $sql, string $event, int $status): JsonResponse
    {
        $connection = $this->branch->connection();
        $connection->beginTransaction();

        try {
            $connection->getPdo()->prepare($sql)->execute();
            $connection->commit();
        } catch (Throwable $exception) {
            // The refusal must not leave a surrounding transaction unusable.
            $connection->rollBack();

            return new JsonResponse(['message' => Str::limit(trim((string) preg_replace('/\s+/', ' ', $exception->getMessage())), 600)], 422);
        }

        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties(['statement' => Str::limit($sql, 2000), 'ip' => $request->ip(), 'branch' => $this->branch->branch()?->name])
            ->log('studio policies');

        return new JsonResponse(['data' => ['statement' => $sql]], $status);
    }
}
