<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\StoreRoleRequest;
use App\Http\Requests\Studio\UpdateRoleRequest;
use App\Services\Studio\Database\StatementRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Studio > Database > Roles: the roles of the PostgreSQL cluster.
 *
 * - GET    /api/studio/roles           the roles (the `pg_*` ones with ?system=1)
 * - POST   /api/studio/roles           create a role
 * - PATCH  /api/studio/roles/{role}    alter a role
 * - DELETE /api/studio/roles/{role}    drop a role
 *
 * Reading is always allowed to an administrator. Writing needs config
 * studio.database_objects.roles.allow_writes (STUDIO_ROLE_WRITES) and a
 * recent authentication. A superuser, a `pg_*` role, the role of the
 * application's own connection and the protected roles are never altered
 * nor dropped, and a role is never created superuser. Roles belong to the
 * cluster: a database branch is not involved.
 */
class RolesController extends Controller
{
    public function __construct(private readonly StatementRunner $runner) {}

    public function index(Request $request): JsonResponse
    {
        $withSystem = $request->boolean('system');

        $rows = $this->runner->connection()->select(<<<'SQL'
            select r.rolname as name, r.rolcanlogin as login, r.rolsuper as superuser, r.rolcreaterole as createrole,
                   r.rolcreatedb as createdb, r.rolbypassrls as bypassrls, r.rolinherit as inherit,
                   r.rolconnlimit as connection_limit,
                   to_char(r.rolvaliduntil at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') as valid_until,
                   (r.rolname = current_user) as is_current,
                   coalesce((select json_agg(m.rolname order by m.rolname) from pg_auth_members am join pg_roles m on m.oid = am.roleid where am.member = r.oid), '[]'::json) as member_of
            from pg_roles r
            order by r.rolname
            SQL);

        $roles = [];

        foreach ($rows as $row) {
            $system = str_starts_with($row->name, 'pg_');

            if ($system && ! $withSystem) {
                continue;
            }

            $reason = $this->protectedReason($row->name, (bool) $row->superuser, (bool) $row->is_current);

            $roles[] = [
                'name' => $row->name,
                'login' => (bool) $row->login,
                'superuser' => (bool) $row->superuser,
                'createrole' => (bool) $row->createrole,
                'createdb' => (bool) $row->createdb,
                'bypassrls' => (bool) $row->bypassrls,
                'inherit' => (bool) $row->inherit,
                'connection_limit' => (int) $row->connection_limit,
                'valid_until' => $row->valid_until,
                'member_of' => json_decode((string) $row->member_of, true) ?: [],
                'system' => $system,
                'current' => (bool) $row->is_current,
                'protected_reason' => $reason,
            ];
        }

        return new JsonResponse(['data' => $roles, 'meta' => ['writable' => $this->writable()]]);
    }

    public function store(StoreRoleRequest $request): JsonResponse
    {
        if (! $this->writable()) {
            return $this->disabled();
        }

        $name = $request->string('name')->toString();

        if ($this->find($name) !== null) {
            return new JsonResponse(['message' => __('studio.role_exists')], 422);
        }

        $options = $this->options($request);
        $pdo = $this->runner->connection()->getPdo();
        $sql = 'create role '.StatementRunner::quote($name).' with '.$this->clauses($options);
        $audited = $sql;

        if (($password = $request->password()) !== null) {
            $sql .= ' password '.$pdo->quote($password);
            $audited .= " password '***'";
        }

        return $this->runner->run($request, $sql, 'role.created', 'studio roles', 201, $audited);
    }

    public function update(UpdateRoleRequest $request, string $role): JsonResponse
    {
        if (! $this->writable()) {
            return $this->disabled();
        }

        if (($refusal = $this->refuse($role)) !== null) {
            return $refusal;
        }

        $options = $this->options($request);
        $clauses = $this->clauses($options);
        $pdo = $this->runner->connection()->getPdo();
        $sql = 'alter role '.StatementRunner::quote($role).' with '.($clauses === '' ? 'inherit' : $clauses);
        $audited = $sql;

        if (($password = $request->password()) !== null) {
            $sql .= ' password '.$pdo->quote($password);
            $audited .= " password '***'";
        }

        return $this->runner->run($request, $sql, 'role.altered', 'studio roles', 200, $audited);
    }

    public function destroy(Request $request, string $role): JsonResponse
    {
        if (! $this->writable()) {
            return $this->disabled();
        }

        if (($refusal = $this->refuse($role)) !== null) {
            return $refusal;
        }

        return $this->runner->run($request, 'drop role '.StatementRunner::quote($role), 'role.dropped', 'studio roles');
    }

    private function writable(): bool
    {
        return (bool) config('studio.database_objects.roles.allow_writes');
    }

    private function disabled(): JsonResponse
    {
        return new JsonResponse(['message' => __('studio.role_writes_disabled')], 403);
    }

    /**
     * The role to change: unknown (404) or never to be touched (403).
     */
    private function refuse(string $role): ?JsonResponse
    {
        $row = $this->find($role);

        if ($row === null) {
            return new JsonResponse(['message' => __('studio.role_unknown')], 404);
        }

        if ($this->protectedReason($row->name, (bool) $row->superuser, (bool) $row->is_current) !== null) {
            return new JsonResponse(['message' => __('studio.role_protected')], 403);
        }

        return null;
    }

    private function find(string $name): ?object
    {
        return $this->runner->connection()->selectOne(
            'select rolname as name, rolsuper as superuser, (rolname = current_user) as is_current from pg_roles where rolname = ?',
            [$name],
        );
    }

    /**
     * Why a role is never altered nor dropped from here, if it is not.
     */
    private function protectedReason(string $name, bool $superuser, bool $current): ?string
    {
        $application = (string) $this->runner->connection()->getConfig('username');

        return match (true) {
            $superuser => 'superuser',
            str_starts_with($name, 'pg_') => 'system',
            $current || $name === $application => 'application',
            in_array($name, (array) config('studio.database_objects.roles.protected_roles', []), true),
            in_array($name, Rls::roleNames(), true) => 'reserved',
            default => null,
        };
    }

    /**
     * The attributes the request sets (`superuser` and `bypassrls` are never among them).
     *
     * @return array<string, bool|int|string>
     */
    private function options(StoreRoleRequest|UpdateRoleRequest $request): array
    {
        $options = [];

        foreach (['login', 'createdb', 'createrole'] as $flag) {
            if ($request->has($flag)) {
                $options[$flag] = $request->boolean($flag);
            }
        }

        if ($request->filled('connection_limit') || $request->input('connection_limit') === 0) {
            $options['connection_limit'] = (int) $request->input('connection_limit');
        }

        if ($request->has('valid_until')) {
            $until = $request->date('valid_until');
            $options['valid_until'] = $until === null ? 'infinity' : $until->utc()->format('Y-m-d H:i:s').'+00';
        }

        return $options;
    }

    /**
     * @param  array<string, bool|int|string>  $options
     */
    private function clauses(array $options): string
    {
        $parts = [];

        foreach (['login' => ['login', 'nologin'], 'createdb' => ['createdb', 'nocreatedb'], 'createrole' => ['createrole', 'nocreaterole']] as $key => [$on, $off]) {
            if (array_key_exists($key, $options)) {
                $parts[] = $options[$key] ? $on : $off;
            }
        }

        if (array_key_exists('connection_limit', $options)) {
            $parts[] = 'connection limit '.(int) $options['connection_limit'];
        }

        if (array_key_exists('valid_until', $options)) {
            $parts[] = "valid until '".$options['valid_until']."'";
        }

        return implode(' ', $parts);
    }
}
