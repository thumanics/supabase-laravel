<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Branches\BranchCommand;
use App\Branches\BranchManager;
use App\Declarative\DeclarativeSchema;

/**
 * Makes the main database what the schema files describe, the way a branch
 * is merged: a backup, the lock of the project, one transaction, and an
 * agreement to each kind of risk. What is applied is what was printed.
 *
 * Refused in production without --force: there, write the migration
 * (`schema:diff --write`), review it and let `migrate` run it.
 */
class SchemaApply extends BranchCommand
{
    protected $signature = 'schema:apply
        {--path= : Directory of the schema files (default: config declarative.path)}
        {--prune : Also drop the tables and the functions no file declares}
        {--allow-destructive : Apply although a table or a column is dropped, or a type changed}
        {--allow-code : Apply although the main database will evaluate functions or expressions of the files}
        {--allow-security : Apply although row level security, a policy, a grant or a SECURITY DEFINER function opens something}
        {--force : Do not ask for confirmation, and run in production}
        {--project= : Reference of the project (registry mode)}';

    protected $description = 'Apply the declarative schema files to the main database';

    public function handle(): int
    {
        if ($this->laravel->environment('production') && ! (bool) $this->option('force')) {
            $this->error('Refused in production: write the migration with `schema:diff --write`, review it and run `migrate` (or pass --force).');

            return self::FAILURE;
        }

        return $this->inProject(function (BranchManager $branches): int {
            $schema = $this->laravel->make(DeclarativeSchema::class);
            $files = $schema->read(SchemaDiff::directory($this->option('path')));
            $prune = (bool) $this->option('prune');
            $diff = $schema->diff($files, $prune);

            SchemaDiff::describe($this, $diff);

            if ($diff['statements'] === []) {
                return self::SUCCESS;
            }

            if (! (bool) $this->option('force') && ! $this->confirm('Apply these '.count($diff['statements']).' statements to the main database?')) {
                $this->warn('Nothing was applied.');

                return self::FAILURE;
            }

            $result = $schema->apply(
                $files,
                $diff['fingerprint'],
                $prune,
                allowDestructive: (bool) $this->option('allow-destructive'),
                allowCode: (bool) $this->option('allow-code'),
                allowSecurity: (bool) $this->option('allow-security'),
                requestedBy: 'cli',
            );

            $this->info(count($result['statements']).' statements applied (backup: '.$result['backup'].').');

            return self::SUCCESS;
        });
    }
}
