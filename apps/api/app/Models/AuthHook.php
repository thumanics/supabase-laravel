<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The configuration of one auth hook point (Studio > Hooks
 * d'authentification). The signing secret of a webhook is in the vault
 * (App\Services\AuthHooks\AuthHooks::secretName), never here.
 *
 * @property int $id
 * @property string $hook
 * @property bool $enabled
 * @property string $type
 * @property ?string $target
 * @property string $failure_mode
 * @property int $timeout_ms
 * @property ?int $updated_by
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class AuthHook extends Model
{
    public const TYPE_POSTGRES = 'postgres';

    public const TYPE_HTTP = 'http';

    public const TYPES = [self::TYPE_POSTGRES, self::TYPE_HTTP];

    public const DENY = 'deny';

    public const ALLOW = 'allow';

    public const FAILURE_MODES = [self::DENY, self::ALLOW];

    protected $table = 'auth_hooks';

    protected $fillable = ['hook', 'enabled', 'type', 'target', 'failure_mode', 'timeout_ms', 'updated_by'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'timeout_ms' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
