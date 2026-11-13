<?php

namespace SupabaseLaravel\Rls\Console;

use Illuminate\Console\Command;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Rls\Schema\RlsSchema;

class SyncGrantsCommand extends Command
{
    protected $signature = 'rls:sync-grants
        {--prune : Revoke anon/authenticated privileges on public tables that are not listed in config}';

    protected $description = 'Grant the tables listed in config/rls.php (exposed + internal) to the anon/authenticated roles';

    public function handle(RlsSchema $schema, RlsManager $rls): int
    {
        if (! $rls->isPostgres()) {
            $this->components->warn('The RLS connection is not PostgreSQL; nothing to do.');

            return self::SUCCESS;
        }

        $granted = $schema->syncGrants((bool) $this->option('prune'));

        foreach ($granted as $table => $roles) {
            $this->components->twoColumnDetail($table, implode(', ', $roles));
        }

        $missing = array_diff(array_keys($schema->grantPlan()), array_keys($granted));

        if ($missing !== []) {
            $this->components->info('Listed but missing tables (skipped): '.implode(', ', $missing));
        }

        $this->components->info(sprintf('%d table(s) granted.', count($granted)));

        return self::SUCCESS;
    }
}
