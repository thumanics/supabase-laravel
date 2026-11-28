<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Extensions in the schema `extensions`, as Supabase keeps them (advisor
 * rule extension_in_public): their functions, operators and types are not
 * listed with the application tables, nor served with them.
 *
 *  - `create schema if not exists extensions`, USAGE for anon,
 *    authenticated and service_role (the roles of the `rls` middleware
 *    still call gen_random_bytes(), compare vectors...);
 *  - every relocatable extension of `public` moved there. ALTER EXTENSION
 *    needs the owner of the extension AND of each of its objects (or a
 *    superuser), plus CREATE on `extensions`. A trusted extension the
 *    connection role created (pgcrypto, from a migration) is its own but its
 *    objects belong to the bootstrap superuser: it is dropped and created
 *    again in `extensions`, same version, unless something depends on it
 *    (DROP refuses, the extension stays). pgvector, which only a superuser
 *    may create, is usually not the role's: it stays in place with a warning
 *    that gives the statement to run as a superuser;
 *  - `extensions` on the search_path of the database, for the sessions of
 *    other tools (psql, pg_dump restores, the Studio SQL editor through
 *    another connection). The application sets its own at connection time
 *    (config/database.php, DB_SEARCH_PATH = public,extensions), which is
 *    what keeps `vector`, `<=>`, `digest()` or `pgp_sym_encrypt()` resolving
 *    without a schema in the code and in the migrations.
 *
 * Every step the connection role may not take is a warning, never an error.
 *
 * down() changes nothing: moving the extensions back to `public` would only
 * bring the warning back, and the search_path keeps working either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $roles = implode(', ', array_map(
            static fn (string $key): string => Sql::literal((string) config("rls.roles.{$key}", $key === 'service' ? 'service_role' : $key)),
            ['anon', 'authenticated', 'service'],
        ));

        DB::connection()->unprepared(<<<SQL
            do \$\$
            declare
                ext record;
                role_name text;
            begin
                if not exists (select 1 from pg_catalog.pg_namespace where nspname = 'extensions') then
                    begin
                        create schema extensions;
                    exception when insufficient_privilege then
                        raise warning 'extensions: the schema extensions could not be created (no CREATE on the database): the extensions stay in public';
                        return;
                    end;
                end if;

                foreach role_name in array array[{$roles}]
                loop
                    continue when not exists (select 1 from pg_catalog.pg_roles where rolname = role_name);

                    begin
                        execute pg_catalog.format('grant usage on schema extensions to %I', role_name);
                    exception when insufficient_privilege then
                        raise warning 'extensions: usage on the schema extensions not granted to % (the connection role does not own the schema)', role_name;
                    end;
                end loop;

                for ext in
                    select e.extname as name, e.extversion as version, e.extrelocatable as relocatable, pg_catalog.pg_get_userbyid(e.extowner) as owner,
                           pg_catalog.pg_has_role(current_user, e.extowner, 'usage') as owned,
                           exists (
                               select 1 from pg_catalog.pg_available_extension_versions v
                               where v.name = e.extname and v.version = e.extversion and v.trusted
                           ) as trusted
                    from pg_catalog.pg_extension e
                    join pg_catalog.pg_namespace n on n.oid = e.extnamespace
                    where n.nspname = 'public'
                    order by e.extname
                loop
                    if not ext.relocatable then
                        raise warning 'extensions: % cannot be moved (not relocatable): drop it and create it again with schema extensions', ext.name;
                        continue;
                    end if;

                    begin
                        execute pg_catalog.format('alter extension %I set schema extensions', ext.name);
                    exception when insufficient_privilege then
                        if ext.owned and ext.trusted then
                            begin
                                execute pg_catalog.format('drop extension %I', ext.name);
                                execute pg_catalog.format('create extension %I with schema extensions version %L', ext.name, ext.version);
                            exception when insufficient_privilege or dependent_objects_still_exist then
                                raise warning 'extensions: % stays in public (objects depend on it, or no CREATE on the schema extensions); as a superuser, in this database: alter extension % set schema extensions', ext.name, ext.name;
                            end;
                        else
                            raise warning 'extensions: % belongs to % and stays in public; as a superuser, in this database: alter extension % set schema extensions', ext.name, ext.owner, ext.name;
                        end if;
                    end;
                end loop;

                begin
                    execute pg_catalog.format('alter database %I set search_path = "\$user", public, extensions', pg_catalog.current_database());
                exception when insufficient_privilege then
                    raise warning 'extensions: the search_path of the database is not set (the connection role does not own it): the application sets its own (DB_SEARCH_PATH)';
                end;
            end
            \$\$;
            SQL);
    }

    public function down(): void {}
};
