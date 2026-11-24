<?php

declare(strict_types=1);

namespace App\Models;

use App\Projects\ProjectContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A database branch: a copy of the database of the installation (or of one
 * project) with a role of its own. The row lives in the database of the
 * installation in single mode, in the platform registry in registry mode;
 * `project_ref` says whose branch it is and every read filters on it
 * (App\Branches\BranchManager). The password of the role is encrypted with
 * the application key.
 *
 * @property int $id
 * @property string $project_ref
 * @property string $name
 * @property string $source_database
 * @property string $db_name
 * @property string $db_username
 * @property string $db_password
 * @property bool $with_data
 * @property string|null $strategy
 * @property string $status
 * @property string|null $source_fingerprint
 * @property string|null $source_schema
 * @property string|null $created_by
 * @property string|null $error
 * @property Carbon|null $expires_at
 * @property Carbon|null $merged_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DatabaseBranch extends Model
{
    public const STATUS_CREATING = 'creating';

    public const STATUS_READY = 'ready';

    public const STATUS_MERGING = 'merging';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DELETED = 'deleted';

    /** A disposable database (BranchManager::scratch): never listed, dropped by `branches:prune` once expired. */
    public const STATUS_SCRATCH = 'scratch';

    /** A disposable database found without a row, whose age the cluster would not tell: dropped on a later pass. */
    public const STATUS_STRAY = 'stray';

    /** @var list<string> the rows that are not branches anybody sees */
    public const HIDDEN = [self::STATUS_DELETED, self::STATUS_SCRATCH, self::STATUS_STRAY];

    protected $table = 'database_branches';

    protected $guarded = [];

    protected $hidden = ['db_password', 'source_schema'];

    public function getConnectionName(): ?string
    {
        return self::registryConnection();
    }

    /** `platform` in registry mode, the database of the installation otherwise. */
    public static function registryConnection(): ?string
    {
        return app(ProjectContext::class)->isRegistry() ? 'platform' : null;
    }

    protected function casts(): array
    {
        return [
            'db_password' => 'encrypted',
            'with_data' => 'boolean',
            'expires_at' => 'datetime',
            'merged_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /** @return HasMany<DatabaseBranchOperation, $this> */
    public function operations(): HasMany
    {
        return $this->hasMany(DatabaseBranchOperation::class, 'branch_id');
    }

    public function expired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
