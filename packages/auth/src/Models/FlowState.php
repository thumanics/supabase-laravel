<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One PKCE flow (GoTrue `flow_state`): started with a `code_challenge`,
 * given a single-use authorization code once the person proved who they
 * are, ended by POST /auth/v1/token?grant_type=pkce.
 *
 * @property string $id
 * @property ?int $user_id
 * @property ?string $auth_code_hash
 * @property string $code_challenge
 * @property string $code_challenge_method
 * @property string $provider_type
 * @property string $authentication_method
 * @property ?Carbon $auth_code_issued_at
 * @property Carbon $expires_at
 */
class FlowState extends Model
{
    use HasUuids;

    public const METHOD_S256 = 's256';

    public const METHOD_PLAIN = 'plain';

    /** Authentication methods (GoTrue `models.AuthenticationMethod`). */
    public const MAGIC_LINK = 'magiclink';

    public const EMAIL_SIGNUP = 'email/signup';

    public const RECOVERY = 'recovery';

    public const INVITE = 'invite';

    public const OAUTH = 'oauth';

    public const SSO = 'sso';

    protected $table = 'auth_flow_states';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'auth_code_issued_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function isExpired(): bool
    {
        return ! $this->expires_at->isFuture();
    }
}
