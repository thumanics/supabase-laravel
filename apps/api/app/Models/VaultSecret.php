<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One secret of the vault (App\Services\Vault\Vault). `ciphertext` and
 * `wrapped_key` never leave the service: they are hidden from any array.
 *
 * @property string $id
 * @property string $name
 * @property string|null $description
 * @property string $ciphertext
 * @property string $wrapped_key
 * @property string $key_id
 * @property int $version
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $last_accessed_at
 */
class VaultSecret extends Model
{
    use HasUuids;

    protected $table = 'vault_secrets';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['ciphertext', 'wrapped_key'];

    protected function casts(): array
    {
        return ['last_accessed_at' => 'datetime'];
    }

    /**
     * @return HasMany<VaultSecretVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(VaultSecretVersion::class, 'secret_id');
    }
}
