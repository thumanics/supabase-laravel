<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Branches\BranchCommand;
use App\Branches\BranchManager;

/**
 * Shows what a branch changed in the schema, and the SQL a merge would run.
 */
class BranchesDiff extends BranchCommand
{
    protected $signature = 'branches:diff {name : Name of the branch} {--sql : Print the migration only} {--project= : Reference of the project (registry mode)}';

    protected $description = 'Show the schema changes of a database branch and the migration that applies them';

    public function handle(): int
    {
        return $this->inProject(function (BranchManager $branches): int {
            $diff = $branches->diff($branches->findOrFail((string) $this->argument('name')));

            if ((bool) $this->option('sql')) {
                foreach ($diff['statements'] as $statement) {
                    $this->line($statement.';');
                }

                return self::SUCCESS;
            }

            if ($diff['changes'] === []) {
                $this->info('The schema of the branch is the one it was created from.');
            }

            foreach ($diff['changes'] as $change) {
                $this->line(sprintf(
                    '%s %-10s %s%s%s%s',
                    ['add' => '+', 'drop' => '-', 'alter' => '~'][$change['action']] ?? '?',
                    $change['kind'],
                    $change['table'] !== null && $change['table'] !== $change['name'] ? $change['table'].'.'.$change['name'] : $change['name'],
                    $change['destructive'] ? '  (destructive)' : '',
                    $change['code'] ? '  (code)' : '',
                    $change['security'] ? '  (security)' : '',
                ));
            }

            if ($diff['source_changed']) {
                $this->warn('The schema of the source changed since the branch was created.');
            }

            return self::SUCCESS;
        });
    }
}
