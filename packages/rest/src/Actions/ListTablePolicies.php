<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Actions;

use Illuminate\Database\Connection;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Orion\GatewayFactory;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Schema\TablePolicy;
use SupabaseLaravel\Rest\Schema\TableSecurity;

/**
 * The row policies of an exposed table, read from pg_policies and
 * pg_class with the application's connection (no RLS middleware: the
 * catalogue is what the owner sees). A table missing from `rest.resources`
 * answers 404 (PGRST205), like its rows would.
 */
class ListTablePolicies
{
    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly GatewayFactory $gateways,
    ) {}

    public function __invoke(string $table): TableSecurity
    {
        $definition = $this->registry->find($table);
        if ($definition === null) {
            throw RestException::tableNotFound($table);
        }

        $model = $this->gateways->make($definition)->model();
        $connection = $model->getConnection();
        if (! $connection instanceof Connection || $connection->getDriverName() !== 'pgsql') {
            throw new RestException(501, 'PT501', 'Row policies are read from PostgreSQL catalogs', null, 'The model of this table is not on a pgsql connection.');
        }

        [$schema, $name] = str_contains($model->getTable(), '.')
            ? explode('.', $model->getTable(), 2)
            : [null, $model->getTable()];

        $security = $connection->selectOne(<<<'SQL'
            select c.relrowsecurity as enabled, c.relforcerowsecurity as forced
            from pg_catalog.pg_class c
            join pg_catalog.pg_namespace n on n.oid = c.relnamespace
            where n.nspname = coalesce(?::text, current_schema()) and c.relname = ?
            SQL, [$schema, $name]);

        $rows = $connection->select(<<<'SQL'
            select p.policyname, p.cmd, p.permissive, p.roles, p.qual, p.with_check
            from pg_catalog.pg_policies p
            where p.schemaname = coalesce(?::text, current_schema()) and p.tablename = ?
            order by p.policyname
            SQL, [$schema, $name]);

        $policies = [];
        foreach ($rows as $object) {
            $row = (array) $object;
            $policies[] = new TablePolicy(
                name: (string) $row['policyname'],
                command: strtoupper((string) $row['cmd']),
                permissive: strtoupper((string) $row['permissive']) === 'PERMISSIVE',
                roles: $this->roles($row['roles']),
                using: $row['qual'] === null ? null : (string) $row['qual'],
                check: $row['with_check'] === null ? null : (string) $row['with_check'],
            );
        }

        $security = $security === null ? [] : (array) $security;

        return new TableSecurity(
            name: $definition->table,
            table: $model->getTable(),
            enabled: (bool) ($security['enabled'] ?? false),
            forced: (bool) ($security['forced'] ?? false),
            policies: $policies,
        );
    }

    /**
     * pg_policies.roles is a name[] that the driver hands over as the
     * literal `{anon,authenticated}` (or `{public}`).
     *
     * @return list<string>
     */
    private function roles(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map('strval', $value));
        }

        $literal = trim((string) $value, '{}');
        if ($literal === '') {
            return [];
        }

        return array_values(array_map(fn (string $role): string => trim($role, '" '), explode(',', $literal)));
    }
}
