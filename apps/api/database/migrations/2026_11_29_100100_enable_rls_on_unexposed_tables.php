<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Row level security on every table of `public` that nobody but its owner
 * and the roles that bypass RLS may reach (advisor rule rls_disabled): the
 * tables of the platform and of the packages that only the connection role
 * (owner) and service_role (BYPASSRLS) read and write. With RLS on and no
 * policy, a role granted the table later sees no row until a policy says
 * which ones (deny by default, as Supabase), instead of every row.
 *
 * Left alone:
 *  - a table granted to anyone else, column grants and PUBLIC included:
 *    anon / authenticated reach the Laravel tables of `rls.grants.internal`
 *    (sessions, cache, settings...) on purpose, without RLS, and a role of
 *    the application (an auth hook, a project role) may read another one;
 *  - partitions (the partitioned table decides) and tables of extensions;
 *  - a table whose owner the connection role is not (nor a superuser): it
 *    would lose its rows on the paths that run as the connection role, and
 *    ALTER TABLE needs the owner anyway; a warning names it;
 *  - everything, with a warning, when service_role exists without BYPASSRLS
 *    (created by a role that was not superuser): the jobs and commands that
 *    run as the service role would then see no row.
 *
 * RLS is not FORCEd: the owner keeps every row.
 *
 * down() changes nothing: a table with RLS on and no policy cannot be told
 * apart from one locked that way on purpose, and RLS without FORCE costs the
 * owner and the service role nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $service = Sql::literal((string) config('rls.roles.service', 'service_role'));

        DB::connection()->unprepared(<<<SQL
            do \$\$
            declare
                item record;
            begin
                if exists (select 1 from pg_catalog.pg_roles where rolname = {$service} and not rolbypassrls) then
                    raise warning 'rls: % has no BYPASSRLS: row level security is not enabled on the tables only the service role reaches (as a superuser: alter role % bypassrls, then run this migration again)', {$service}, {$service};
                    return;
                end if;

                for item in {$this->candidates('not c.relrowsecurity')}
                loop
                    if not item.owned then
                        raise warning 'rls: % is not owned by the connection role: row level security left off', item.target;
                        continue;
                    end if;

                    begin
                        execute pg_catalog.format('alter table %s enable row level security', item.target);
                    exception when insufficient_privilege then
                        raise warning 'rls: % could not be altered: row level security left off', item.target;
                    end;
                end loop;
            end
            \$\$;
            SQL);
    }

    public function down(): void {}

    /**
     * The tables of `public` that match $condition (on `c`, pg_class) and
     * that no role reaches but their owner and the roles that bypass RLS.
     */
    private function candidates(string $condition): string
    {
        return <<<SQL
            select c.oid::regclass::text as target,
                   (pg_catalog.pg_has_role(current_user, c.relowner, 'usage')
                    or coalesce((select r.rolsuper from pg_catalog.pg_roles r where r.rolname = current_user), false)) as owned
            from pg_catalog.pg_class c
            join pg_catalog.pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public'
              and c.relkind in ('r', 'p')
              and not c.relispartition
              and {$condition}
              and not exists (
                  select 1 from pg_catalog.pg_depend d
                  where d.classid = 'pg_catalog.pg_class'::regclass and d.objid = c.oid and d.deptype = 'e'
              )
              and not exists (
                  select 1
                  from (
                      select acl.grantee from pg_catalog.aclexplode(c.relacl) acl
                      union all
                      select acl.grantee
                      from pg_catalog.pg_attribute a, pg_catalog.aclexplode(a.attacl) acl
                      where a.attrelid = c.oid and a.attnum > 0 and not a.attisdropped
                  ) grants
                  where grants.grantee <> c.relowner
                    and (grants.grantee = 0 or not exists (
                        select 1 from pg_catalog.pg_roles r
                        where r.oid = grants.grantee and (r.rolsuper or r.rolbypassrls)
                    ))
              )
            order by c.relname
            SQL;
    }
};
