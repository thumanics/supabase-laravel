<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Branches\BranchCommand;
use App\Branches\BranchManager;
use App\Models\DatabaseBranch;

/**
 * Lists the database branches of the installation (or of a project).
 */
class BranchesList extends BranchCommand
{
    protected $signature = 'branches:list {--project= : Reference of the project (registry mode)}';

    protected $description = 'List the database branches';

    public function handle(): int
    {
        return $this->inProject(function (BranchManager $branches): int {
            $this->table(
                ['Name', 'Status', 'Data', 'Strategy', 'Created by', 'Created', 'Expires'],
                $branches->list()->map(static fn (DatabaseBranch $branch): array => [
                    $branch->name,
                    $branch->status.($branch->expired() ? ' (expired)' : ''),
                    $branch->with_data ? 'yes' : 'no',
                    (string) $branch->strategy,
                    (string) $branch->created_by,
                    (string) $branch->created_at?->toDateTimeString(),
                    (string) $branch->expires_at?->toDateTimeString(),
                ])->all(),
            );

            return self::SUCCESS;
        });
    }
}
