<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A previous encrypted version of a vault secret (kept for rollback).
 *
 * @property int $id
 * @property string $secret_id
 * @property int $version
 * @property string $ciphertext
 * @property string $wrapped_key
 * @property string $key_id
 * @property int|null $created_by
 */
class VaultSecretVersion extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'vault_secret_versions';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['ciphertext', 'wrapped_key'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
