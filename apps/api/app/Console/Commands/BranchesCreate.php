<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Branches\BranchCommand;
use App\Branches\BranchManager;

/**
 * Creates a database branch: a copy of the database (schema only unless
 * `--with-data`) in a database and under a role of its own.
 */
class BranchesCreate extends BranchCommand
{
    protected $signature = 'branches:create {name : Name of the branch (a-z, 0-9, - and _)}
        {--from= : Source of the copy: only `main` (the database itself) exists}
        {--with-data : Copy the rows too (personal data included)}
        {--project= : Reference of the project (registry mode)}';

    protected $description = 'Create a database branch to try a schema change on a copy';

    public function handle(): int
    {
        $from = $this->option('from');

        if (is_string($from) && $from !== '' && $from !== 'main') {
            $this->error('A branch is copied from the main database only (--from=main).');

            return self::FAILURE;
        }

        if ((bool) $this->option('with-data')) {
            $this->warn('The branch will hold a copy of every row, personal data included.');
        }

        return $this->inProject(function (BranchManager $branches): int {
            $branch = $branches->create((string) $this->argument('name'), (bool) $this->option('with-data'), 'cli');

            $this->info("Branch {$branch->name} is ready ({$branch->strategy}".($branch->expires_at === null ? '' : ', expires '.$branch->expires_at->toDateTimeString()).').');

            return self::SUCCESS;
        });
    }
}
