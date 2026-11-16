<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A passkey of an account. `credential_id` and `public_key` are base64url
 * encoded; the public key never leaves the server.
 *
 * @property string $id
 * @property int|string $user_id
 * @property string $credential_id
 * @property string $public_key
 * @property int $sign_count
 * @property ?list<string> $transports
 * @property ?string $aaguid
 * @property ?bool $backup_eligible
 * @property ?bool $backed_up
 * @property ?string $friendly_name
 * @property ?Carbon $last_used_at
 * @property ?Carbon $created_at
 */
class WebAuthnCredential extends Model
{
    use HasUuids;

    protected $table = 'auth_webauthn_credentials';

    protected $guarded = [];

    protected $hidden = ['public_key'];

    protected function casts(): array
    {
        return [
            'sign_count' => 'integer',
            'transports' => 'array',
            'backup_eligible' => 'boolean',
            'backed_up' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toPublic(): array
    {
        return [
            'id' => $this->id,
            'friendly_name' => $this->friendly_name,
            'transports' => $this->transports ?? [],
            'aaguid' => $this->aaguid,
            'backed_up' => $this->backed_up,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
