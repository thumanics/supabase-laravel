<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Branches\BranchCommand;
use App\Branches\BranchManager;

/**
 * Drops the database and the role of a branch.
 */
class BranchesDelete extends BranchCommand
{
    protected $signature = 'branches:delete {name : Name of the branch} {--force : Do not ask for confirmation} {--project= : Reference of the project (registry mode)}';

    protected $description = 'Delete a database branch (its database and its role)';

    public function handle(): int
    {
        return $this->inProject(function (BranchManager $branches): int {
            $branch = $branches->findOrFail((string) $this->argument('name'));

            if (! (bool) $this->option('force') && ! $this->confirm("Drop the database of branch {$branch->name}?")) {
                $this->warn('Nothing was deleted.');

                return self::FAILURE;
            }

            $branches->delete($branch, 'cli');
            $this->info("Branch {$branch->name} deleted.");

            return self::SUCCESS;
        });
    }
}
