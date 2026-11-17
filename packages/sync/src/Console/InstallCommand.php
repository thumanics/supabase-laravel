<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Console;

use Illuminate\Console\Command;
use RuntimeException;
use SupabaseLaravel\Sync\Schema\JournalSchema;
use SupabaseLaravel\Sync\Support\SyncTables;

/**
 * Puts the capture triggers on the synchronised tables, or takes them off.
 *
 *   php artisan sync:install                   the tables of config('sync.tables')
 *   php artisan sync:install categories        one table of that list
 *   php artisan sync:install --remove          take the triggers off every table that has them
 *   php artisan sync:install roles --remove    take them off one table
 *
 * Idempotent: an existing trigger is replaced. A table that must never be
 * synchronised (secrets, internals) or whose primary key is not a single
 * column is refused, and nothing is installed for it.
 */
class InstallCommand extends Command
{
    protected $signature = 'sync:install
        {tables?* : Tables to install (default: sync.tables)}
        {--remove : Take the triggers off instead}';

    protected $description = 'Install (or remove) the change-journal triggers of the synchronised tables';

    public function handle(JournalSchema $schema, SyncTables $tables): int
    {
        $schema->assertSupported();

        /** @var list<string> $named */
        $named = array_values((array) $this->argument('tables'));

        if ((bool) $this->option('remove')) {
            $targets = $named !== [] ? $named : array_keys($schema->installed());
            foreach ($targets as $table) {
                $schema->remove($table);
                $this->components->info("Triggers removed from [{$table}].");
            }

            return self::SUCCESS;
        }

        $configured = $tables->configured();
        $targets = $named !== [] ? $named : $configured;
        $failed = false;

        foreach ($targets as $table) {
            if (! in_array($table, $configured, true)) {
                $this->components->error("[{$table}] is not in sync.tables.");
                $failed = true;

                continue;
            }
            if (($reason = $tables->forbidden($table)) !== null) {
                $this->components->error("[{$table}] cannot be synchronised: {$reason}.");
                $failed = true;
            }
        }

        if ($failed) {
            return self::FAILURE;
        }

        $schema->installFunction();

        foreach ($targets as $table) {
            try {
                $key = $schema->install($table);
                $this->components->info("[{$table}] is synchronised (key: {$key}).");
            } catch (RuntimeException $exception) {
                $this->components->error($exception->getMessage());
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
