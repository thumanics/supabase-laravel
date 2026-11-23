<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An OAuth client (App\Services\OAuth). Its id is the public `client_id`.
 * A confidential client holds a secret, of which only the SHA-256 is stored.
 *
 * @property string $id
 * @property string $name
 * @property list<string> $redirect_uris
 * @property string $type public|confidential
 * @property string|null $secret_hash
 * @property int|null $created_by
 * @property list<string> $allowed_scopes
 * @property Carbon|null $revoked_at
 */
class OAuthClient extends Model
{
    use HasUuids;

    public const TYPE_PUBLIC = 'public';

    public const TYPE_CONFIDENTIAL = 'confidential';

    protected $table = 'oauth_clients';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['secret_hash'];

    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'allowed_scopes' => 'array',
            'revoked_at' => 'datetime',
        ];
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isConfidential(): bool
    {
        return $this->type === self::TYPE_CONFIDENTIAL;
    }

    /** Registered by RFC 7591 (nobody vouches for it). */
    public function isDynamic(): bool
    {
        return $this->created_by === null;
    }
}
