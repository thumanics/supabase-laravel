<?php

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $status
 * @property string $algorithm
 * @property string $private_key
 * @property array<string, string> $public_jwk
 * @property ?Carbon $activated_at
 * @property ?Carbon $retired_at
 */
class SigningKey extends Model
{
    use HasUuids;

    public const STANDBY = 'standby';

    public const CURRENT = 'current';

    public const PREVIOUS = 'previous';

    public const RETIRED = 'retired';

    protected $table = 'auth_signing_keys';

    protected $guarded = [];

    protected $hidden = ['private_key'];

    protected function casts(): array
    {
        return [
            'private_key' => 'encrypted',
            'public_jwk' => 'array',
            'activated_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function toJwk(): array
    {
        return array_merge($this->public_jwk, [
            'kid' => $this->id,
            'alg' => $this->algorithm,
            'use' => 'sig',
        ]);
    }
}
