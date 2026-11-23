<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A single-use authorization code (60 seconds). Only its SHA-256 is stored.
 *
 * @property string $id
 * @property string $code_hash
 * @property string $client_id
 * @property int $user_id
 * @property list<string> $scopes
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property string|null $access_token_id
 */
class OAuthAuthCode extends Model
{
    use HasUuids;

    protected $table = 'oauth_auth_codes';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
