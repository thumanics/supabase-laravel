<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\ResumableUpload;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Models\StorageObjectLink;

/**
 * Read-only view of the Row Level Security state of the storage tables:
 * whether RLS is enabled / forced on each one and the policies attached to
 * it (pg_policies). The "Policies" view of the Supabase Storage explorer
 * (https://supabase.com/docs/guides/storage/security/access-control) reads
 * the same catalog; nothing here writes anything.
 *
 * The catalog is read under the caller's own connection role (the rls
 * middleware's transaction when it is active): pg_policies and pg_class are
 * readable by every role, so an administrator needs no service role.
 */
class PolicyCatalog
{
    /**
     * @return array{tables: list<array{name: string, rls_enabled: bool, rls_forced: bool}>, policies: list<array<string, mixed>>}
     */
    public function describe(): array
    {
        /** @var Connection $connection */
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return ['tables' => [], 'policies' => []];
        }

        $tables = $this->tables($connection);

        return [
            'tables' => $this->tableStates($connection, $tables),
            'policies' => array_map(
                static fn (PolicyDefinition $policy): array => $policy->toApi(),
                $this->policies($connection, $tables),
            ),
        ];
    }

    /**
     * Storage tables, with the connection prefix, in display order.
     *
     * @return list<string>
     */
    private function tables(Connection $connection): array
    {
        $prefix = $connection->getTablePrefix();

        return array_map(
            static fn (string $table): string => $prefix.$table,
            [
                (new Bucket)->getTable(),
                (new StorageObject)->getTable(),
                (new ResumableUpload)->getTable(),
                (new StorageObjectLink)->getTable(),
            ],
        );
    }

    /**
     * @param  list<string>  $tables
     * @return list<array{name: string, rls_enabled: bool, rls_forced: bool}>
     */
    private function tableStates(Connection $connection, array $tables): array
    {
        $rows = $connection->table('pg_catalog.pg_class as c')
            ->join('pg_catalog.pg_namespace as n', 'n.oid', '=', 'c.relnamespace')
            ->where('n.nspname', '=', $this->schema($connection))
            ->whereIn('c.relname', $tables)
            ->select(['c.relname', 'c.relrowsecurity', 'c.relforcerowsecurity'])
            ->get()
            ->keyBy('relname');

        $states = [];

        foreach ($tables as $table) {
            /** @var object{relname: string, relrowsecurity: bool, relforcerowsecurity: bool}|null $row */
            $row = $rows->get($table);

            if ($row === null) {
                continue;
            }

            $states[] = [
                'name' => $table,
                'rls_enabled' => (bool) $row->relrowsecurity,
                'rls_forced' => (bool) $row->relforcerowsecurity,
            ];
        }

        return $states;
    }

    /**
     * @param  list<string>  $tables
     * @return list<PolicyDefinition>
     */
    private function policies(Connection $connection, array $tables): array
    {
        $rows = $connection->table('pg_catalog.pg_policies')
            ->where('schemaname', '=', $this->schema($connection))
            ->whereIn('tablename', $tables)
            ->select(['tablename', 'policyname', 'cmd', 'permissive', 'roles', 'qual', 'with_check'])
            ->get();

        $order = array_flip($tables);
        $policies = [];

        /** @var object{tablename: string, policyname: string, cmd: string, permissive: string, roles: string, qual: string|null, with_check: string|null} $row */
        foreach ($rows as $row) {
            $policies[] = new PolicyDefinition(
                table: $row->tablename,
                name: $row->policyname,
                command: strtolower($row->cmd),
                permissive: strtoupper($row->permissive) === 'PERMISSIVE',
                roles: $this->roles($row->roles),
                using: $row->qual,
                withCheck: $row->with_check,
            );
        }

        usort($policies, static fn (PolicyDefinition $a, PolicyDefinition $b): int => [$order[$a->table] ?? PHP_INT_MAX, $a->name] <=> [$order[$b->table] ?? PHP_INT_MAX, $b->name]);

        return $policies;
    }

    /**
     * pg_policies.roles is a name[] rendered as `{anon,authenticated}`.
     *
     * @return list<string>
     */
    private function roles(string $roles): array
    {
        $trimmed = trim($roles, '{}');

        if ($trimmed === '') {
            return [];
        }

        return array_values(array_map(
            static fn (string $role): string => trim($role, '"'),
            explode(',', $trimmed),
        ));
    }

    /**
     * First schema of the connection's search_path (`public` by default).
     */
    private function schema(Connection $connection): string
    {
        $schema = $connection->getConfig('search_path') ?? $connection->getConfig('schema');

        if (is_array($schema)) {
            $schema = $schema[0] ?? 'public';
        }

        $first = trim(explode(',', (string) ($schema ?: 'public'))[0], " \"'");

        return $first === '' || $first === '$user' ? 'public' : $first;
    }
}
