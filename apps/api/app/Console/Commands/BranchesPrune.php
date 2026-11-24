<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Branches\BranchManager;
use App\Projects\ProjectContext;
use Illuminate\Console\Command;

/**
 * Drops the database branches whose time is over (config branches.ttl_hours).
 * Scheduled daily. In registry mode the branches of every project are
 * looked at: dropping one needs nothing of its project.
 */
class BranchesPrune extends Command
{
    protected $signature = 'branches:prune';

    protected $description = 'Delete the expired database branches';

    public function handle(BranchManager $branches, ProjectContext $context): int
    {
        $dropped = $branches->prune($context->isRegistry());

        $this->info("{$dropped} expired branch(es) deleted.");

        return self::SUCCESS;
    }
}
