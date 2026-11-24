<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Branches\BranchCommand;
use App\Branches\BranchManager;

/**
 * Applies the schema changes of a branch to the main database (never the
 * rows): one transaction, after a backup, under the lock of the project.
 * What is applied is what was printed: a branch that changed between the
 * listing and the confirmation is not merged.
 */
class BranchesMerge extends BranchCommand
{
    protected $signature = 'branches:merge {name : Name of the branch}
        {--accept-source-changes : Merge although the schema of the source changed since the branch was created}
        {--allow-destructive : Merge although a table or a column is dropped, or a type changed}
        {--allow-code : Merge although the main database will evaluate functions or expressions of the branch}
        {--allow-security : Merge although row level security, a policy, a grant or a SECURITY DEFINER function opens something}
        {--force : Do not ask for confirmation}
        {--project= : Reference of the project (registry mode)}';

    protected $description = 'Merge the schema changes of a database branch into the main database';

    public function handle(): int
    {
        return $this->inProject(function (BranchManager $branches): int {
            $branch = $branches->findOrFail((string) $this->argument('name'));
            $diff = $branches->diff($branch);

            foreach ($diff['statements'] as $statement) {
                $this->line($statement.';');
            }

            foreach (['code' => 'make the main database evaluate code of the branch (--allow-code)', 'security' => 'open something (--allow-security)', 'destructive' => 'may lose data (--allow-destructive)'] as $flag => $meaning) {
                if ($diff[$flag] > 0) {
                    $this->warn($diff[$flag].' change(s) '.$meaning.'.');
                }
            }

            if ($diff['statements'] !== [] && ! (bool) $this->option('force')
                && ! $this->confirm('Apply these '.count($diff['statements']).' statements to the main database?')) {
                $this->warn('Nothing was merged.');

                return self::FAILURE;
            }

            // The fingerprint of what was printed above: the merge reads the branch again and refuses another diff.
            $result = $branches->merge(
                $branch,
                $diff['fingerprint'],
                acceptSourceChanges: (bool) $this->option('accept-source-changes'),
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
