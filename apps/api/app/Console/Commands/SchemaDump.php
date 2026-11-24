<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Branches\BranchCommand;
use App\Branches\BranchManager;
use App\Declarative\DeclarativeSchema;

/**
 * Writes the schema `public` as SQL files: one per table, the functions and
 * the row policies. Running it twice on the same schema changes nothing.
 */
class SchemaDump extends BranchCommand
{
    protected $signature = 'schema:dump
        {--path= : Directory of the schema files (default: config declarative.path)}
        {--clean : Remove the files that describe a table or a function the database does not have}
        {--project= : Reference of the project (registry mode)}';

    protected $description = 'Write the current schema as declarative SQL files';

    public function handle(): int
    {
        return $this->inProject(function (BranchManager $branches): int {
            $schema = $this->laravel->make(DeclarativeSchema::class);
            $directory = SchemaDiff::directory($this->option('path'));
            $result = $schema->write($directory, $schema->dump(), (bool) $this->option('clean'));

            $this->info("{$result['written']} file(s) written to {$directory}".($result['removed'] > 0 ? ", {$result['removed']} removed" : '').'.');

            if ($result['removed'] === 0 && $result['stale'] !== []) {
                $this->warn('Not in the database (kept; --clean removes them): '.implode(', ', $result['stale']));
            }

            return self::SUCCESS;
        });
    }
}
