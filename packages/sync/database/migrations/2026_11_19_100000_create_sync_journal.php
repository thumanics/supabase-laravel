<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Sync\Schema\JournalSchema;
use SupabaseLaravel\Sync\Support\SyncTables;

/**
 * The change journal of the offline synchronisation:
 *  - sync_changes: one row per insert, update or delete of a synchronised
 *    table, written by an AFTER trigger in the writer's transaction (gone
 *    with a rollback), carrying the transaction id that makes a cursor safe
 *    against late commits;
 *  - sync_meta: the stored epoch and the prune mark;
 *  - schema `sync` + function sync.capture_changes() (SECURITY DEFINER), then
 *    the triggers of the tables of config('sync.tables') that exist.
 *
 * Neither table is granted to anon / authenticated: the deny-by-default
 * privileges of the rls package keep the journal out of reach of SQL run
 * under a user's role; the pull reads it as the service role.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        $schema = app(JournalSchema::class);
        $schema->assertSupported();
        $schema->createTables();
        $schema->installFunction();

        $tables = app(SyncTables::class);

        foreach ($tables->configured() as $table) {
            if ($tables->forbidden($table) === null && Schema::hasTable($table)) {
                $schema->install($table);
            }
        }
    }

    public function down(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        $schema = app(JournalSchema::class);

        foreach (array_keys($schema->installed()) as $table) {
            $schema->remove($table);
        }

        $schema->dropFunction();
        $schema->dropTables();
    }

    private function isPostgres(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }
};
