<?php

declare(strict_types=1);

namespace App\Platform;

use App\Models\Platform\ProjectApiKey;
use App\Projects\Project;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Issues and checks the API keys of the projects: `sl_pk_` + 40 random
 * characters (publishable, for the clients) and `sl_sk_` + 40 (secret, server
 * to server). The clear key exists only in the return value of create(); the
 * registry keeps its sha256. A key only counts in the project it was issued
 * for.
 */
class ProjectApiKeys
{
    public const PREFIXES = [
        ProjectApiKey::PUBLISHABLE => 'sl_pk_',
        ProjectApiKey::SECRET => 'sl_sk_',
    ];

    /** Length of the stored prefix: the marker plus 8 characters of the secret. */
    private const PREFIX_LENGTH = 14;

    /**
     * @return array{0: ProjectApiKey, 1: string} the record and the clear key
     */
    public function create(int $projectId, string $kind, string $name, ?Carbon $expiresAt = null): array
    {
        if (! isset(self::PREFIXES[$kind])) {
            throw new InvalidArgumentException('Unknown kind of key.');
        }

        do {
            $key = self::PREFIXES[$kind].Str::random(40);
            $prefix = substr($key, 0, self::PREFIX_LENGTH);
        } while (ProjectApiKey::query()->where('prefix', $prefix)->exists());

        $record = ProjectApiKey::query()->create([
            'project_id' => $projectId,
            'kind' => $kind,
            'name' => $name,
            'prefix' => $prefix,
            'hash' => hash('sha256', $key),
            'expires_at' => $expiresAt,
        ]);

        return [$record, $key];
    }

    /** Does the value claim to be a project key (well formed or not)? */
    public static function claimsToBeKey(?string $value): bool
    {
        return is_string($value) && (str_starts_with($value, 'sl_pk_') || str_starts_with($value, 'sl_sk_'));
    }

    public static function looksLikeKey(?string $value): bool
    {
        // Exactly the shape create() issues: anything else never reaches the database.
        return is_string($value) && preg_match('/\Asl_[ps]k_[A-Za-z0-9]{40}\z/', $value) === 1;
    }

    /**
     * The live key of THIS project the value is, or null: unknown, of another
     * project, revoked or expired. The hash is compared in constant time.
     */
    public function verify(?string $key, Project $project): ?ProjectApiKey
    {
        if (! self::looksLikeKey($key) || $project->id === null) {
            return null;
        }

        $record = ProjectApiKey::query()
            ->where('prefix', substr((string) $key, 0, self::PREFIX_LENGTH))
            ->where('project_id', $project->id)
            ->first();

        // Compared even when nothing was found, so both outcomes cost the same.
        $matches = hash_equals($record === null ? str_repeat('0', 64) : $record->hash, hash('sha256', (string) $key));

        if ($record === null || ! $matches || $record->isRevoked() || $record->isExpired()) {
            return null;
        }

        if (! str_starts_with((string) $key, self::PREFIXES[$record->kind] ?? "\0")) {
            return null;
        }

        return $record;
    }

    public function revoke(ProjectApiKey $key): void
    {
        if ($key->revoked_at === null) {
            $key->forceFill(['revoked_at' => now()])->save();
        }
    }
}
