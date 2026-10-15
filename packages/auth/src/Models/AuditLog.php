<?php

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property ?int $user_id
 * @property ?string $session_id
 * @property string $event
 * @property ?string $ip
 * @property ?string $user_agent
 * @property ?array<string, mixed> $payload
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'auth_audit_log';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
