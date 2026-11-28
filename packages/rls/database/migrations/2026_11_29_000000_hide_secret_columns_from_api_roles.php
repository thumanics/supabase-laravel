<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SupabaseLaravel\Rls\Schema\RlsSchema;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * The secret columns of `rls.grants.secret_columns` (users.password and
 * remember_token, personal_access_tokens.token, webhooks.secret...) taken
 * away from anon and authenticated on a database migrated before the grant
 * sync knew them: SELECT on every other column instead of the whole table
 * (RlsSchema::hideSecretColumns(), what `rls:sync-grants`, the RLS
 * foundations and Rls::expose() now do on their own).
 *
 * Each table in a savepoint of its own: a table the connection role does not
 * own (it may not change its grants) is skipped with a warning.
 *
 * down() gives the roles that read part of such a table their table-level
 * SELECT back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $schema = app(RlsSchema::class);

        foreach (array_keys($schema->secretColumns()) as $table) {
            $this->guarded($table, fn () => $schema->hideSecretColumns($table));
        }
    }

    public function down(): void
    {
        if ($this->connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $schema = app(RlsSchema::class);

        foreach (array_keys($schema->secretColumns()) as $table) {
            foreach ([$schema->roleName('anon'), $schema->roleName('authenticated')] as $role) {
                $reads = $this->connection()->selectOne(
                    "select pg_catalog.has_any_column_privilege(r.oid, c.oid, 'SELECT') as reads
                     from pg_catalog.pg_class c, pg_catalog.pg_roles r
                     where c.oid = pg_catalog.to_regclass(?) and r.rolname = ?",
                    [$table, $role],
                );

                if ($reads !== null && (bool) $reads->reads) {
                    $this->guarded($table, fn () => $this->connection()->statement(sprintf('grant select on table %s to %s', Sql::identifier($table), Sql::role($role))));
                }
            }
        }
    }

    private function guarded(string $table, Closure $change): void
    {
        try {
            $this->connection()->transaction($change);
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '42501') {
                throw $exception;
            }

            Log::warning("rls: the grants of table {$table} were not changed (the connection role does not own it).");
        }
    }

    private function connection(): ConnectionInterface
    {
        $name = config('rls.connection');

        return DB::connection(is_string($name) && $name !== '' ? $name : null);
    }
};
