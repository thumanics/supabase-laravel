<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What was done on a database branch (create, merge, delete, prune), kept
 * next to the branch: who asked, when, and the clean error of a failure.
 *
 * @property int $id
 * @property int $branch_id
 * @property string $type
 * @property string $status running, done, failed
 * @property string|null $detail
 * @property string|null $error
 * @property string|null $requested_by
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class DatabaseBranchOperation extends Model
{
    protected $table = 'database_branch_operations';

    protected $guarded = [];

    public function getConnectionName(): ?string
    {
        return DatabaseBranch::registryConnection();
    }

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
