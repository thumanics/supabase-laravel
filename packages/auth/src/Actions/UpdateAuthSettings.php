<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * Stores the auth settings an administrator changed (one transaction),
 * drops the cache, and writes which keys changed to the auth audit log
 * (the values are configuration, not secrets).
 */
final class UpdateAuthSettings
{
    public function __construct(
        private readonly AuthSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $values  validated keys of UpdateAuthSettingsRequest
     * @param  list<string>  $reset  keys whose override is removed (back to the config value)
     * @return array<string, mixed> the effective settings after the write
     */
    public function handle(array $values, ?Authenticatable $actor = null, ?string $sessionId = null, array $reset = []): array
    {
        $before = $this->settings->all();
        $actorId = $actor?->getAuthIdentifier();

        $after = $this->settings->update($values, is_numeric($actorId) ? (int) $actorId : null, $reset);

        $changed = [];
        foreach ($after as $key => $value) {
            if ($value !== $before[$key]) {
                $changed[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }

        if ($changed !== [] || $reset !== []) {
            $this->audit->log(AuditLogger::SETTINGS_UPDATED, $actor, $sessionId, array_filter(['changed' => $changed, 'reset' => $reset]));
        }

        return $after;
    }
}
