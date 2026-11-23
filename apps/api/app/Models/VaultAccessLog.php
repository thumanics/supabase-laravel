<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An access to a vault secret: who (a user or a system component) did what.
 * Never holds a value.
 *
 * @property int $id
 * @property string|null $secret_id
 * @property string $secret_name
 * @property string $actor_type
 * @property string $actor
 * @property string $action
 * @property string|null $ip
 */
class VaultAccessLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'vault_access_log';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
