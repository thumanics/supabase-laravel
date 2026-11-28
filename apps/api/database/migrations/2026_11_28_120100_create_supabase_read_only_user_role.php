<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `supabase_read_only_user`, the role of Supabase's read-only SQL: NOLOGIN,
 * BYPASSRLS (it reads what the administrator reads), member of
 * pg_read_all_data and nothing else, `default_transaction_read_only` on.
 * Studio > SQL switches to it (SET LOCAL ROLE) in read mode, so a statement
 * that turns the transaction back to read write still cannot write.
 *
 * The connection role is made a member WITHOUT inheritance (PostgreSQL 16+):
 * it may SET ROLE to it, it does not gain pg_read_all_data itself.
 *
 * The role is cluster-wide: created when missing, never dropped. Each step
 * needs a privilege a project role does not have (CREATEROLE, a superuser for
 * BYPASSRLS and pg_read_all_data): a refused step is a warning, and Studio
 * keeps its read-only transaction alone when the role is not usable (see
 * SqlController::useReadOnlyRole()).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::connection()->unprepared(<<<'SQL'
            do $$
            begin
                if not exists (select 1 from pg_catalog.pg_roles where rolname = 'supabase_read_only_user') then
                    begin
                        create role supabase_read_only_user nologin bypassrls;
                    exception when insufficient_privilege then
                        begin
                            create role supabase_read_only_user nologin;
                            raise warning 'supabase_read_only_user created without BYPASSRLS (needs a superuser): Studio SQL keeps the read-only transaction alone';
                        exception when insufficient_privilege then
                            raise warning 'supabase_read_only_user not created (needs CREATEROLE): Studio SQL keeps the read-only transaction alone';
                            return;
                        end;
                    end;
                end if;

                if not pg_catalog.pg_has_role('supabase_read_only_user', 'pg_read_all_data', 'MEMBER') then
                    begin
                        grant pg_read_all_data to supabase_read_only_user;
                    exception when insufficient_privilege then
                        raise warning 'pg_read_all_data not granted to supabase_read_only_user (needs a superuser)';
                    end;
                end if;

                if not exists (
                    select 1 from pg_catalog.pg_roles
                    where rolname = 'supabase_read_only_user' and 'default_transaction_read_only=on' = any(coalesce(rolconfig, '{}'))
                ) then
                    begin
                        alter role supabase_read_only_user set default_transaction_read_only = on;
                    exception when insufficient_privilege then
                        raise warning 'default_transaction_read_only not set on supabase_read_only_user';
                    end;
                end if;

                if not pg_catalog.pg_has_role(current_user, 'supabase_read_only_user', 'MEMBER') then
                    begin
                        if current_setting('server_version_num')::int >= 160000 then
                            execute 'grant supabase_read_only_user to current_user with inherit false, set true';
                        else
                            execute 'grant supabase_read_only_user to current_user';
                        end if;
                    exception when insufficient_privilege then
                        raise warning 'supabase_read_only_user not granted to %: Studio SQL keeps the read-only transaction alone', current_user;
                    end;
                end if;
            end
            $$;
            SQL);
    }

    /**
     * The role stays: cluster-wide, possibly used by the other databases.
     */
    public function down(): void {}
};
