<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > Hooks d'authentification. One row per hook point an administrator
 * configured (the others keep their defaults). The signing secret of a
 * webhook is never a column: it lives in the vault.
 *
 * The PostgreSQL implementation calls `schema.function(event jsonb)` under a
 * dedicated role (config auth-hooks.postgres.role, `supabase_auth_admin`),
 * created here when the connection role may create roles. It owns nothing:
 * an administrator grants it what the function needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('auth_hooks')) {
            Schema::create('auth_hooks', function (Blueprint $table): void {
                $table->id();
                $table->string('hook', 40)->unique();
                $table->boolean('enabled')->default(false);
                // postgres | http
                $table->string('type', 16);
                // `schema.function` or an https URL.
                $table->text('target')->nullable();
                // deny | allow
                $table->string('failure_mode', 8);
                $table->unsignedInteger('timeout_ms');
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        $this->createRole();
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_hooks');
    }

    /**
     * Roles belong to the cluster, not to the database: the role is created
     * once and never dropped. Without the right to create it, the hooks of
     * type `postgres` fail (and follow their failure mode) until somebody does.
     */
    private function createRole(): void
    {
        $connection = DB::connection();
        $role = (string) config('auth-hooks.postgres.role', 'supabase_auth_admin');

        if ($connection->getDriverName() !== 'pgsql' || preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            return;
        }

        $connection->unprepared(<<<SQL
            do \$\$
            begin
                if not exists (select 1 from pg_catalog.pg_roles where rolname = '{$role}') then
                    begin
                        execute format('create role %I nologin noinherit', '{$role}');
                    exception when insufficient_privilege then
                        raise warning 'auth hooks: role % not created (needs CREATEROLE); create it and grant it to the connection role', '{$role}';
                    end;
                end if;

                if exists (select 1 from pg_catalog.pg_roles where rolname = '{$role}') then
                    if not pg_catalog.pg_has_role(current_user, '{$role}', 'member') then
                        begin
                            execute format('grant %I to %I', '{$role}', current_user);
                        exception when insufficient_privilege then
                            raise warning 'auth hooks: role % could not be granted to %', '{$role}', current_user;
                        end;
                    end if;

                    execute format('grant usage on schema public to %I', '{$role}');
                end if;
            end
            \$\$;
            SQL);
    }
};
