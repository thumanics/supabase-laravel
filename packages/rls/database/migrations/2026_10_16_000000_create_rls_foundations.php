<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rls\Schema\RlsSchema;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Supabase-style foundations:
 *  - schema `auth` with auth.uid(), auth.jwt(), auth.role(), auth.email(), auth.aal(),
 *    auth.session_id(), auth.has_permission(text), auth.has_role(text);
 *  - NOLOGIN roles anon / authenticated / service_role (BYPASSRLS when the migration
 *    runs as a superuser), granted to the connection role so `SET LOCAL ROLE` works;
 *  - deny-by-default privileges: service_role gets ALL on public tables (now and by
 *    default privileges), anon/authenticated only get the tables listed in
 *    config('rls.grants') plus USAGE on sequences.
 *
 * Roles are cluster-wide: created only when missing, never dropped by down().
 * Requires CREATEROLE (superuser for BYPASSRLS) the first time it runs on a cluster.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->connection()->getDriverName() !== 'pgsql') {
            return;
        }

        [$anon, $authenticated, $service] = $this->roles();
        $all = Sql::roles([$anon, $authenticated, $service]);
        $connectionRole = $this->connectionRole();

        $this->connection()->unprepared(<<<SQL
            create schema if not exists auth;

            do \$\$
            begin
                if not exists (select 1 from pg_catalog.pg_roles where rolname = {$this->lit($anon)}) then
                    execute format('create role %I nologin noinherit', {$this->lit($anon)});
                end if;

                if not exists (select 1 from pg_catalog.pg_roles where rolname = {$this->lit($authenticated)}) then
                    execute format('create role %I nologin noinherit', {$this->lit($authenticated)});
                end if;

                if not exists (select 1 from pg_catalog.pg_roles where rolname = {$this->lit($service)}) then
                    begin
                        execute format('create role %I nologin noinherit bypassrls', {$this->lit($service)});
                    exception when insufficient_privilege then
                        execute format('create role %I nologin noinherit', {$this->lit($service)});
                        raise warning 'rls: role % created without BYPASSRLS (needs a superuser); give it explicit policies or run "alter role % bypassrls" as a superuser', {$this->lit($service)}, {$this->lit($service)};
                    end;
                end if;

                -- Membership lets the connection role SET LOCAL ROLE to any of the three.
                if not pg_catalog.pg_has_role({$this->lit($connectionRole)}, {$this->lit($authenticated)}, 'member') then
                    execute format('grant %I, %I, %I to %I', {$this->lit($anon)}, {$this->lit($authenticated)}, {$this->lit($service)}, {$this->lit($connectionRole)});
                end if;
            end
            \$\$;

            grant usage on schema public to {$all};
            grant usage on schema auth to {$all};

            -- Sequences: inserts into bigserial tables need nextval().
            grant usage, select on all sequences in schema public to {$all};
            alter default privileges in schema public grant usage, select on sequences to {$all};

            -- service_role: everything, now and for future tables.
            grant all on all tables in schema public to {$this->ident($service)};
            alter default privileges in schema public grant all on tables to {$this->ident($service)};
            SQL);

        $this->dropUidWhenTypeChanged($uidType = (string) config('rls.uid_type', 'bigint'));
        $this->connection()->unprepared($this->functionsSql($uidType));

        $this->connection()->unprepared(<<<SQL
            grant execute on all functions in schema auth to {$all};
            alter default privileges in schema auth grant execute on functions to {$all};
            SQL);

        app(RlsSchema::class)->syncGrants();
    }

    public function down(): void
    {
        if ($this->connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $this->connection()->unprepared(<<<'SQL'
            drop function if exists auth.has_permission(text);
            drop function if exists auth.has_role(text);
            drop function if exists auth.session_id();
            drop function if exists auth.aal();
            drop function if exists auth.email();
            drop function if exists auth.uid();
            drop function if exists auth.role();
            drop function if exists auth.jwt();
            SQL);

        // Roles stay (cluster-wide, possibly used by other databases). The schema is
        // dropped only when nothing else (e.g. the auth package) lives in it.
        try {
            $this->connection()->unprepared('drop schema if exists auth');
        } catch (Throwable) {
            // Schema not empty: keep it.
        }
    }

    /**
     * `create or replace` cannot change a return type: drop auth.uid() first when
     * rls.uid_type changed (fails loudly if policies still depend on it).
     */
    protected function dropUidWhenTypeChanged(string $uidType): void
    {
        $current = $this->connection()->selectOne(<<<'SQL'
            select pg_catalog.format_type(p.prorettype, null) as type
            from pg_catalog.pg_proc p
            join pg_catalog.pg_namespace n on n.oid = p.pronamespace
            where n.nspname = 'auth' and p.proname = 'uid' and p.pronargs = 0
            SQL);

        if ($current !== null && $current->type !== $uidType) {
            $this->connection()->unprepared('drop function auth.uid()');
        }
    }

    protected function functionsSql(string $uidType): string
    {
        $claim = fn (string $name) => "nullif(pg_catalog.current_setting('request.jwt.claim.{$name}', true), '')";

        $uidCast = match ($uidType) {
            'bigint' => "case when sub ~ '^[0-9]{1,19}\$' then sub::bigint else null end",
            'uuid' => "case when sub ~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\$' then sub::uuid else null end",
            'text' => 'sub',
            default => throw new InvalidArgumentException("Unsupported rls.uid_type [{$uidType}]; use bigint, uuid or text."),
        };

        return <<<SQL
            -- Full claim set published by the `rls` middleware (or the legacy single-claim GUC).
            create or replace function auth.jwt() returns jsonb
            language sql stable
            set search_path = ''
            as \$\$
                select coalesce(
                    nullif(pg_catalog.current_setting('request.jwt.claim', true), ''),
                    nullif(pg_catalog.current_setting('request.jwt.claims', true), '')
                )::jsonb
            \$\$;

            create or replace function auth.role() returns text
            language sql stable
            set search_path = ''
            as \$\$
                select coalesce({$claim('role')}, auth.jwt() ->> 'role')
            \$\$;

            -- `sub` is a string in the claims; users.id is a {$uidType} in this application.
            create or replace function auth.uid() returns {$uidType}
            language sql stable
            set search_path = ''
            as \$\$
                select {$uidCast}
                from (select coalesce({$claim('sub')}, auth.jwt() ->> 'sub') as sub) as claims
            \$\$;

            create or replace function auth.email() returns text
            language sql stable
            set search_path = ''
            as \$\$
                select coalesce({$claim('email')}, auth.jwt() ->> 'email')
            \$\$;

            create or replace function auth.aal() returns text
            language sql stable
            set search_path = ''
            as \$\$
                select coalesce({$claim('aal')}, auth.jwt() ->> 'aal')
            \$\$;

            create or replace function auth.session_id() returns text
            language sql stable
            set search_path = ''
            as \$\$
                select coalesce({$claim('session_id')}, auth.jwt() ->> 'session_id')
            \$\$;

            -- spatie/permission names published in app_metadata.permissions / app_metadata.roles.
            create or replace function auth.has_permission(permission text) returns boolean
            language sql stable
            set search_path = ''
            as \$\$
                select coalesce(pg_catalog.jsonb_exists(auth.jwt() -> 'app_metadata' -> 'permissions', permission), false)
            \$\$;

            create or replace function auth.has_role(role_name text) returns boolean
            language sql stable
            set search_path = ''
            as \$\$
                select coalesce(pg_catalog.jsonb_exists(auth.jwt() -> 'app_metadata' -> 'roles', role_name), false)
            \$\$;
            SQL;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    protected function roles(): array
    {
        return [
            (string) config('rls.roles.anon', 'anon'),
            (string) config('rls.roles.authenticated', 'authenticated'),
            (string) config('rls.roles.service', 'service_role'),
        ];
    }

    protected function connectionRole(): string
    {
        return (string) $this->connection()->selectOne('select current_user as role')->role;
    }

    protected function connection(): ConnectionInterface
    {
        $name = config('rls.connection');

        return DB::connection(is_string($name) && $name !== '' ? $name : null);
    }

    protected function lit(string $value): string
    {
        return Sql::literal($value);
    }

    protected function ident(string $value): string
    {
        return Sql::identifier($value);
    }
};
