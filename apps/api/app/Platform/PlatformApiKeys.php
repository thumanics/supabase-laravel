<?php

declare(strict_types=1);

namespace App\Platform;

use App\Models\Platform\PlatformApiKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Issues and checks the keys of the platform management API
 * (`sl_plk_` + 40 random characters). The clear key exists only in the
 * return value of create(); the registry keeps its sha256.
 */
class PlatformApiKeys
{
    public const PREFIX = 'sl_plk_';

    /** Length of the stored prefix: the marker plus 8 characters of the secret. */
    private const PREFIX_LENGTH = 15;

    public const SCOPES = [
        'projects:read',
        'projects:write',
        'keys:manage',
        'backups:read',
        'backups:write',
        'settings:write',
        'usage:read',
    ];

    /**
     * Whether a scope name is known (`*` included).
     */
    public static function isKnownScope(string $scope): bool
    {
        return $scope === '*' || in_array($scope, self::SCOPES, true);
    }

    /**
     * @param  list<string>  $scopes  `*` for full power
     * @param  list<string>  $projectRefs  empty: every project
     * @return array{0: PlatformApiKey, 1: string} the record and the clear key
     */
    public function create(string $name, ?Carbon $expiresAt = null, array $scopes = ['*'], array $projectRefs = []): array
    {
        do {
            $key = self::PREFIX.Str::random(40);
            $prefix = substr($key, 0, self::PREFIX_LENGTH);
        } while (PlatformApiKey::query()->where('prefix', $prefix)->exists());

        $record = PlatformApiKey::query()->create([
            'name' => $name,
            'prefix' => $prefix,
            'hash' => hash('sha256', $key),
            'expires_at' => $expiresAt,
            'scopes' => array_values(array_unique($scopes === [] ? ['*'] : $scopes)),
            'project_refs' => $projectRefs === [] ? null : array_values(array_unique($projectRefs)),
        ]);

        return [$record, $key];
    }

    public static function looksLikeKey(?string $bearer): bool
    {
        // Exactly the shape create() issues: anything else (invalid UTF-8
        // included) never reaches the database.
        return is_string($bearer) && preg_match('/\Asl_plk_[A-Za-z0-9]{40}\z/', $bearer) === 1;
    }

    /**
     * The record of a presented key, whatever its state (revoked, expired),
     * or null when the key is unknown. The hash is compared in constant time.
     */
    public function find(string $key): ?PlatformApiKey
    {
        if (! self::looksLikeKey($key)) {
            return null;
        }

        $record = PlatformApiKey::query()->where('prefix', substr($key, 0, self::PREFIX_LENGTH))->first();
        $hash = hash('sha256', $key);

        // Compared even when the prefix is unknown, so both outcomes cost the same.
        $matches = hash_equals($record === null ? str_repeat('0', 64) : $record->hash, $hash);

        return $record !== null && $matches ? $record : null;
    }

    public function revoke(PlatformApiKey $key): void
    {
        if ($key->revoked_at === null) {
            $key->forceFill(['revoked_at' => now()])->save();
        }
    }
}
