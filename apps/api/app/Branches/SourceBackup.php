<?php

declare(strict_types=1);

namespace App\Branches;

/**
 * The backup taken of the source database right before a merge changes it.
 */
interface SourceBackup
{
    /**
     * @return string what was written (an archive name), for the trace of the merge
     *
     * @throws BranchException when no backup could be taken: the merge does not start
     */
    public function run(?string $requestedBy): string;
}
