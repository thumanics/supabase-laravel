<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Console;

use Illuminate\Console\Command;
use SupabaseLaravel\Realtime\Schema\PublicationSchema;

/**
 * Apply config('realtime.publications') to the database: install or refresh
 * the capture triggers of the declared tables (and the trigger function);
 * with --prune, drop the triggers of tables no longer declared.
 */
class SyncPublicationsCommand extends Command
{
    protected $signature = 'realtime:sync {--prune : Drop the triggers of tables that are no longer published}';

    protected $description = 'Install the realtime capture triggers declared in config/realtime.php';

    public function handle(PublicationSchema $schema): int
    {
        if ($schema->connection()->getDriverName() !== 'pgsql') {
            $this->error('Realtime publications need PostgreSQL.');

            return self::FAILURE;
        }

        $result = $schema->sync((bool) $this->option('prune'));

        foreach ($result['published'] as $table) {
            $this->line("published: {$table}");
        }

        foreach ($result['missing'] as $table) {
            $this->warn("missing table (not published): {$table}");
        }

        foreach ($result['pruned'] as $table) {
            $this->line("unpublished: {$table}");
        }

        $this->info(sprintf('%d table(s) published.', count($result['published'])));

        return self::SUCCESS;
    }
}
