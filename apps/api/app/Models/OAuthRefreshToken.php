<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A rotating refresh token. Only its SHA-256 is stored. Every token of one
 * authorization shares a `family_id` (the id of the authorization code).
 *
 * @property string $id
 * @property string $token_hash
 * @property string $client_id
 * @property int $user_id
 * @property list<string> $scopes
 * @property string $family_id
 * @property string|null $access_token_id
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 * @property string|null $replaced_by
 */
class OAuthRefreshToken extends Model
{
    use HasUuids;

    protected $table = 'oauth_refresh_tokens';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
