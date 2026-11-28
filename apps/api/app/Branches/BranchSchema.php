<?php

declare(strict_types=1);

namespace App\Branches;

use Illuminate\Database\Connection;

/**
 * The schema `public` of one database, read from the catalogs: tables with
 * their columns, constraints, indexes, row policies and grants, and the
 * functions (with who may execute them, and whether they run with the rights
 * of their owner). Objects that belong to an extension are left out, and so
 * are the rows: only definitions are ever read.
 *
 * The snapshot is plain data with sorted keys: two databases with the same
 * schema give the same fingerprint, whoever owns the objects.
 *
 * @phpstan-type TableSnapshot array{rls: bool, force_rls: bool, columns: array<string, array{type: string, not_null: bool, default: string|null, identity: string, generated: string}>, constraints: array<string, array{type: string, definition: string}>, indexes: array<string, string>, expression_indexes: list<string>, policies: array<string, array{permissive: string, command: string, roles: list<string>, using: string|null, check: string|null}>, grants: list<string>}
 * @phpstan-type SchemaSnapshot array{tables: array<string, TableSnapshot>, functions: array<string, string>, routines: array<string, array{definer: bool, grants: list<string>}>}
 */
class BranchSchema
{
    private const NOT_EXTENSION = "not exists (select 1 from pg_catalog.pg_depend e where e.classid = '%s'::regclass and e.objid = %s and e.deptype = 'e')";

    /**
     * @return SchemaSnapshot
     */
    public function snapshot(Connection $connection): array
    {
        $tables = [];
        $ownTable = sprintf(self::NOT_EXTENSION, 'pg_catalog.pg_class', 'c.oid');

        foreach ($connection->select(<<<SQL
            select c.relname as table_name, c.relrowsecurity as rls, c.relforcerowsecurity as force_rls,
                   a.attname as column_name, pg_catalog.format_type(a.atttypid, a.atttypmod) as type,
                   a.attnotnull as not_null, pg_catalog.pg_get_expr(d.adbin, d.adrelid) as default_value,
                   a.attidentity as identity, a.attgenerated as generated
            from pg_catalog.pg_class c
            join pg_catalog.pg_namespace n on n.oid = c.relnamespace
            left join pg_catalog.pg_attribute a on a.attrelid = c.oid and a.attnum > 0 and not a.attisdropped
            left join pg_catalog.pg_attrdef d on d.adrelid = c.oid and d.adnum = a.attnum
            where n.nspname = 'public' and c.relkind = 'r' and not c.relispartition and {$ownTable}
            order by c.relname, a.attnum
            SQL) as $row) {
            $tables[$row->table_name] ??= [
                'rls' => (bool) $row->rls,
                'force_rls' => (bool) $row->force_rls,
                'columns' => [],
                'constraints' => [],
                'indexes' => [],
                'expression_indexes' => [],
                'policies' => [],
                'grants' => [],
            ];

            if ($row->column_name !== null) {
                $tables[$row->table_name]['columns'][$row->column_name] = [
                    'type' => (string) $row->type,
                    'not_null' => (bool) $row->not_null,
                    'default' => $row->default_value === null ? null : (string) $row->default_value,
                    'identity' => (string) $row->identity,
                    'generated' => (string) $row->generated,
                ];
            }
        }

        foreach ($connection->select(<<<'SQL'
            select c.relname as table_name, con.conname as name, con.contype as type, pg_catalog.pg_get_constraintdef(con.oid) as definition
            from pg_catalog.pg_constraint con
            join pg_catalog.pg_class c on c.oid = con.conrelid
            join pg_catalog.pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public' and con.contype in ('p', 'u', 'c', 'f', 'x')
            order by c.relname, con.conname
            SQL) as $row) {
            if (isset($tables[$row->table_name])) {
                $tables[$row->table_name]['constraints'][$row->name] = ['type' => (string) $row->type, 'definition' => (string) $row->definition];
            }
        }

        foreach ($connection->select(<<<'SQL'
            select c.relname as table_name, i.relname as name, pg_catalog.pg_get_indexdef(x.indexrelid) as definition,
                   (x.indexprs is not null or x.indpred is not null) as evaluates
            from pg_catalog.pg_index x
            join pg_catalog.pg_class i on i.oid = x.indexrelid
            join pg_catalog.pg_class c on c.oid = x.indrelid
            join pg_catalog.pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public'
              and not exists (select 1 from pg_catalog.pg_constraint con where con.conindid = x.indexrelid)
            order by c.relname, i.relname
            SQL) as $row) {
            if (isset($tables[$row->table_name])) {
                $tables[$row->table_name]['indexes'][$row->name] = (string) $row->definition;

                // An index on an expression, or a partial one: building it evaluates that expression on every row.
                if ((bool) $row->evaluates) {
                    $tables[$row->table_name]['expression_indexes'][] = (string) $row->name;
                }
            }
        }

        foreach ($connection->select(<<<'SQL'
            select tablename as table_name, policyname as name, permissive, cmd as command,
                   pg_catalog.array_to_string(roles, ',') as roles, qual as using_expression, with_check as check_expression
            from pg_catalog.pg_policies
            where schemaname = 'public'
            order by tablename, policyname
            SQL) as $row) {
            if (isset($tables[$row->table_name])) {
                $roles = array_values(array_filter(explode(',', (string) $row->roles), static fn (string $role): bool => $role !== ''));
                sort($roles);

                $tables[$row->table_name]['policies'][$row->name] = [
                    'permissive' => (string) $row->permissive,
                    'command' => (string) $row->command,
                    'roles' => $roles,
                    'using' => $row->using_expression === null ? null : (string) $row->using_expression,
                    'check' => $row->check_expression === null ? null : (string) $row->check_expression,
                ];
            }
        }

        // What the owner holds is left out: the owner of a branch is not the owner of its source.
        foreach ($connection->select(<<<'SQL'
            select c.relname as table_name, coalesce(r.rolname, 'public') as grantee, a.privilege_type as privilege
            from pg_catalog.pg_class c
            join pg_catalog.pg_namespace n on n.oid = c.relnamespace
            cross join lateral pg_catalog.aclexplode(c.relacl) a
            left join pg_catalog.pg_roles r on r.oid = a.grantee
            where n.nspname = 'public' and c.relkind = 'r' and a.grantee <> c.relowner
            order by c.relname, 2, 3
            SQL) as $row) {
            if (isset($tables[$row->table_name])) {
                $tables[$row->table_name]['grants'][] = $row->grantee.':'.$row->privilege;
            }
        }

        $functions = [];
        $routines = [];
        $ownFunction = sprintf(self::NOT_EXTENSION, 'pg_catalog.pg_proc', 'p.oid');

        foreach ($connection->select(<<<SQL
            select pg_catalog.format('%I.%I(%s)', n.nspname, p.proname, pg_catalog.pg_get_function_identity_arguments(p.oid)) as signature,
                   pg_catalog.pg_get_functiondef(p.oid) as definition, p.prosecdef as definer
            from pg_catalog.pg_proc p
            join pg_catalog.pg_namespace n on n.oid = p.pronamespace
            where n.nspname = 'public' and p.prokind in ('f', 'p') and {$ownFunction}
            order by 1
            SQL) as $row) {
            $functions[(string) $row->signature] = (string) $row->definition;
            $routines[(string) $row->signature] = ['definer' => (bool) $row->definer, 'grants' => []];
        }

        // Who may execute each function, PUBLIC included (an ACL that was never
        // touched is NULL and means the default one: the owner and PUBLIC).
        foreach ($connection->select(<<<SQL
            select pg_catalog.format('%I.%I(%s)', n.nspname, p.proname, pg_catalog.pg_get_function_identity_arguments(p.oid)) as signature,
                   coalesce(r.rolname, 'public') as grantee
            from pg_catalog.pg_proc p
            join pg_catalog.pg_namespace n on n.oid = p.pronamespace
            cross join lateral pg_catalog.aclexplode(coalesce(p.proacl, pg_catalog.acldefault('f', p.proowner))) a
            left join pg_catalog.pg_roles r on r.oid = a.grantee
            where n.nspname = 'public' and p.prokind in ('f', 'p') and a.privilege_type = 'EXECUTE'
              and a.grantee <> p.proowner and {$ownFunction}
            order by 1, 2
            SQL) as $row) {
            if (isset($routines[(string) $row->signature])) {
                $routines[(string) $row->signature]['grants'][] = $row->grantee.':EXECUTE';
            }
        }

        ksort($tables);

        return ['tables' => $tables, 'functions' => $functions, 'routines' => $routines];
    }

    /**
     * @param  SchemaSnapshot  $snapshot
     */
    public function fingerprint(array $snapshot): string
    {
        return hash('sha256', (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Names of the extensions installed in the database (plpgsql apart), as
     * DatabaseProvisioner::secureDatabase() takes them: `public.<name>` for
     * one still in `public` (its copy keeps it there: the dump names its
     * types `public.<type>`), the bare name otherwise (schema `extensions`).
     *
     * @return list<string>
     */
    public function extensions(Connection $connection): array
    {
        return array_map(
            static fn (object $row): string => ((string) $row->nspname === 'public' ? 'public.' : '').$row->extname,
            $connection->select(<<<'SQL'
                select e.extname, n.nspname
                from pg_catalog.pg_extension e
                join pg_catalog.pg_namespace n on n.oid = e.extnamespace
                where e.extname <> 'plpgsql'
                order by e.extname
                SQL),
        );
    }
}
