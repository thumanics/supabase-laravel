<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rls\Support\RoleSettings;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Role-level timeouts, Supabase style (`rls.role_timeouts`: anon 3s,
 * authenticated 8s): `alter role ... in database <this one> set ...`, so
 * another database of the cluster keeps its own values.
 *
 * Recorded for the tools that log in as these roles: PostgreSQL applies role
 * settings at login only, never on SET ROLE, so the `rls` middleware sets
 * them again, transaction-local, when it switches role.
 *
 * Guarded like the RLS foundations: a missing role is skipped, a value
 * already recorded is not written again, and a connection role that may not
 * alter the role (neither superuser nor ADMIN on it) only gets a warning
 * (the project provisioner, which runs as the administration role, records
 * them for the databases of the projects).
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($this->settings() as [$role, $name, $value]) {
            $this->connection()->unprepared($this->block($role, sprintf(
                <<<'SQL'
                    if not exists (
                        select 1 from pg_catalog.pg_db_role_setting s
                        join pg_catalog.pg_database d on d.oid = s.setdatabase
                        where s.setrole = r_oid and d.datname = pg_catalog.current_database() and %3$s = any(s.setconfig)
                    ) then
                        execute pg_catalog.format('alter role %%I in database %%I set %2$s = %%L', %1$s, pg_catalog.current_database(), %4$s);
                    end if;
                    SQL,
                Sql::literal($role),
                $name,
                Sql::literal($name.'='.$value),
                Sql::literal($value),
            )));
        }
    }

    public function down(): void
    {
        if ($this->connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($this->settings() as [$role, $name]) {
            $this->connection()->unprepared($this->block($role, sprintf(
                "execute pg_catalog.format('alter role %%I in database %%I reset %2\$s', %1\$s, pg_catalog.current_database());",
                Sql::literal($role),
                $name,
            )));
        }
    }

    /**
     * Runs $body when the role exists (its oid in `r_oid`), a refusal for
     * lack of privilege becoming a warning.
     */
    protected function block(string $role, string $body): string
    {
        $literal = Sql::literal($role);

        return <<<SQL
            do \$\$
            declare
                r_oid oid := (select oid from pg_catalog.pg_roles where rolname = {$literal});
            begin
                if r_oid is null then
                    return;
                end if;

                begin
                    {$body}
                exception when insufficient_privilege then
                    raise warning 'rls: the timeouts of role % are not recorded (the connection role may not alter it); the rls middleware still applies them', {$literal};
                end;
            end
            \$\$;
            SQL;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}> role, setting, value
     */
    protected function settings(): array
    {
        $config = app('config');
        $settings = [];

        foreach (RoleSettings::KEYS as $key) {
            $role = (string) config("rls.roles.{$key}", '');

            if ($role === '') {
                continue;
            }

            Sql::identifier($role);

            foreach (RoleSettings::of($config, $key) as $name => $value) {
                $settings[] = [$role, $name, $value];
            }
        }

        return $settings;
    }

    protected function connection(): ConnectionInterface
    {
        $name = config('rls.connection');

        return DB::connection(is_string($name) && $name !== '' ? $name : null);
    }
};
