<?php

declare(strict_types=1);

namespace App\Services\Vault;

use App\Models\PlatformSetting;
use App\Models\VaultAccessLog;
use App\Models\VaultSecret;
use App\Models\VaultSecretVersion;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The secrets vault (Studio > Coffre de secrets), service side only: no SQL
 * view, no API returns a value except the audited reveal.
 *
 * Envelope encryption (MasterKeys): each version of a secret has its own data
 * key, wrapped by the master key, so rotating the master key re-wraps data keys
 * without touching a value. The last N previous versions are kept for rollback.
 * Every access is logged in vault_access_log (never a value); the reads of a
 * system component are logged once per window, a user's reveal always.
 */
class Vault
{
    public const REFERENCE_PREFIX = 'vault:';

    private const ENVELOPES_CACHE = 'vault.envelopes';

    private const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{1,158}$/';

    public function __construct(
        private readonly MasterKeys $keys,
        private readonly Cache $cache,
        private readonly Config $config,
    ) {}

    public static function reference(string $name): string
    {
        return self::REFERENCE_PREFIX.$name;
    }

    public static function isReference(?string $raw): bool
    {
        return is_string($raw) && str_starts_with($raw, self::REFERENCE_PREFIX) && strlen($raw) > strlen(self::REFERENCE_PREFIX);
    }

    public static function nameFromReference(string $raw): string
    {
        return substr($raw, strlen(self::REFERENCE_PREFIX));
    }

    public function exists(string $name): bool
    {
        return isset($this->envelopes()[$name]);
    }

    /**
     * The value of a secret for a system component, or null when it does not
     * exist or cannot be decrypted.
     */
    public function get(string $name, string $component = 'system'): ?string
    {
        return $this->getMany([$name], $component)[$name] ?? null;
    }

    /**
     * @param  list<string>  $names
     * @return array<string, string> name => value, the missing or unreadable ones absent
     */
    public function getMany(array $names, string $component = 'system'): array
    {
        $envelopes = $this->envelopes();
        $out = [];

        foreach ($names as $name) {
            $envelope = $envelopes[$name] ?? null;
            if ($envelope === null) {
                continue;
            }

            try {
                $out[$name] = $this->keys->open($envelope['ciphertext'], $envelope['wrapped_key'], $envelope['key_id'], $envelope['id'].':'.$envelope['version']);
            } catch (VaultException) {
                continue;
            }

            $this->recordSystemRead($envelope['id'], $name, $component);
        }

        return $out;
    }

    /**
     * Reveal for a user: always logged. Null when the secret does not exist.
     */
    public function reveal(string $name, int $userId, ?string $ip = null): ?string
    {
        $secret = VaultSecret::query()->where('name', $name)->first();
        if ($secret === null) {
            return null;
        }

        $value = $this->decryptSecret($secret);
        $secret->forceFill(['last_accessed_at' => now()])->saveQuietly();
        $this->log($secret->id, $name, 'user', (string) $userId, 'reveal', $ip);

        return $value;
    }

    /**
     * Creates the secret or stores a new version of it.
     *
     * @throws VaultException
     */
    public function put(string $name, string $value, ?string $description = null, ?int $userId = null, string $actor = 'system', bool $updateDescription = false): VaultSecret
    {
        return $this->store($name, $value, $description, $userId, $actor, 'write', $updateDescription);
    }

    /**
     * A new value for an existing secret: a new version, logged as `rotate`.
     *
     * @throws VaultException
     */
    public function rotate(string $name, string $value, ?int $userId = null, ?string $ip = null): VaultSecret
    {
        if (! VaultSecret::query()->where('name', $name)->exists()) {
            throw new VaultException('not_found');
        }

        return $this->store($name, $value, null, $userId, $userId !== null ? (string) $userId : 'system', 'rotate', false, $ip);
    }

    /**
     * Makes a previous version current again, as a new version.
     *
     * @throws VaultException
     */
    public function rollback(string $name, int $version, ?int $userId = null, ?string $ip = null): VaultSecret
    {
        $secret = VaultSecret::query()->where('name', $name)->first();
        if ($secret === null) {
            throw new VaultException('not_found');
        }

        $old = VaultSecretVersion::query()->where('secret_id', $secret->id)->where('version', $version)->first();
        if ($old === null) {
            throw new VaultException('unknown_version');
        }

        $value = $this->keys->open($old->ciphertext, $old->wrapped_key, $old->key_id, $secret->id.':'.$old->version);

        return $this->store($name, $value, null, $userId, $userId !== null ? (string) $userId : 'system', 'rollback', false, $ip);
    }

    /**
     * @return list<string> the components that hold a reference to the secret
     */
    public function usedBy(string $name): array
    {
        try {
            return PlatformSetting::query()
                ->where('value', self::reference($name))
                ->orderBy('key')
                ->pluck('key')
                ->map(static fn (string $key): string => 'platform_settings:'.$key)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @throws VaultException `in_use` while a component references it
     */
    public function delete(string $name, ?int $userId = null, ?string $ip = null): void
    {
        $secret = VaultSecret::query()->where('name', $name)->first();
        if ($secret === null) {
            throw new VaultException('not_found');
        }

        if ($this->usedBy($name) !== []) {
            throw new VaultException('in_use');
        }

        $this->deleteUnchecked($secret, $userId !== null ? 'user' : 'system', $userId !== null ? (string) $userId : 'system', $ip);
    }

    /**
     * Deletion by the component that owned the reference (a settings reset).
     */
    public function forget(string $name, string $component): void
    {
        $secret = VaultSecret::query()->where('name', $name)->first();

        if ($secret !== null) {
            $this->deleteUnchecked($secret, 'system', $component, null);
        }
    }

    /**
     * Re-wraps every data key (current versions and kept ones) under the
     * current master key. Values are never decrypted.
     *
     * @return array{rewrapped: int, current: int, failed: int}
     */
    public function rewrapAll(): array
    {
        $current = $this->keys->current()['id'];
        $count = ['rewrapped' => 0, 'current' => 0, 'failed' => 0];

        $apply = function (object $row, string $aad) use ($current, &$count): void {
            if ($row->key_id === $current) {
                $count['current']++;

                return;
            }

            $wrapped = $this->keys->rewrap($row->wrapped_key, $row->key_id, $aad);
            if ($wrapped === null) {
                $count['failed']++;

                return;
            }

            $row->forceFill($wrapped)->saveQuietly();
            $count['rewrapped']++;
        };

        VaultSecret::query()->each(fn (VaultSecret $secret) => $apply($secret, $secret->id.':'.$secret->version));
        VaultSecretVersion::query()->each(fn (VaultSecretVersion $version) => $apply($version, $version->secret_id.':'.$version->version));

        $this->forgetCache();

        return $count;
    }

    public function forgetCache(): void
    {
        try {
            $this->cache->forget(self::ENVELOPES_CACHE);
        } catch (Throwable) {
            // Expires on its own.
        }
    }

    /**
     * @return array<string, array{id: string, version: int, ciphertext: string, wrapped_key: string, key_id: string}>
     */
    private function envelopes(): array
    {
        try {
            $cached = $this->cache->get(self::ENVELOPES_CACHE);
            if (is_array($cached)) {
                return $cached;
            }

            $all = [];
            foreach (VaultSecret::query()->get(['id', 'name', 'version', 'ciphertext', 'wrapped_key', 'key_id']) as $row) {
                $all[$row->name] = [
                    'id' => $row->id,
                    'version' => (int) $row->version,
                    'ciphertext' => $row->ciphertext,
                    'wrapped_key' => $row->wrapped_key,
                    'key_id' => $row->key_id,
                ];
            }

            $this->cache->put(self::ENVELOPES_CACHE, $all, 300);

            return $all;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @throws VaultException
     */
    private function decryptSecret(VaultSecret $secret): string
    {
        return $this->keys->open($secret->ciphertext, $secret->wrapped_key, $secret->key_id, $secret->id.':'.$secret->version);
    }

    /**
     * @throws VaultException
     */
    private function store(string $name, string $value, ?string $description, ?int $userId, string $actor, string $action, bool $updateDescription, ?string $ip = null): VaultSecret
    {
        $actor = $userId !== null ? (string) $userId : $actor;

        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new VaultException('invalid_name');
        }
        if ($value === '') {
            throw new VaultException('empty_value');
        }

        $secret = DB::transaction(function () use ($name, $value, $description, $userId, $updateDescription): VaultSecret {
            $secret = VaultSecret::query()->where('name', $name)->lockForUpdate()->first();

            if ($secret === null) {
                $id = (string) Str::uuid();
                $secret = new VaultSecret;
                $secret->forceFill(['id' => $id, 'name' => $name, 'description' => $description, 'version' => 1, 'created_by' => $userId, 'updated_by' => $userId]);
                $secret->forceFill($this->keys->seal($value, $id.':1'));
                $secret->save();

                return $secret;
            }

            VaultSecretVersion::query()->create([
                'secret_id' => $secret->id,
                'version' => $secret->version,
                'ciphertext' => $secret->ciphertext,
                'wrapped_key' => $secret->wrapped_key,
                'key_id' => $secret->key_id,
                'created_by' => $secret->updated_by,
            ]);

            $next = $secret->version + 1;
            $secret->forceFill(['version' => $next, 'updated_by' => $userId] + $this->keys->seal($value, $secret->id.':'.$next));
            if ($updateDescription) {
                $secret->description = $description;
            }
            $secret->save();

            $keep = max(1, (int) $this->config->get('vault.versions_kept', 5));
            $stale = VaultSecretVersion::query()->where('secret_id', $secret->id)->orderByDesc('version')->skip($keep)->take(1000)->pluck('id');
            if ($stale->isNotEmpty()) {
                VaultSecretVersion::query()->whereIn('id', $stale)->delete();
            }

            return $secret;
        });

        $this->forgetCache();
        $this->log($secret->id, $name, $userId !== null ? 'user' : 'system', $actor, $action, $ip);

        return $secret;
    }

    private function deleteUnchecked(VaultSecret $secret, string $actorType, string $actor, ?string $ip): void
    {
        $id = $secret->id;
        $name = $secret->name;
        $secret->delete();

        $this->forgetCache();
        $this->log($id, $name, $actorType, $actor, 'delete', $ip);
    }

    private function recordSystemRead(string $id, string $name, string $component): void
    {
        $window = (int) $this->config->get('vault.system_read_log_window', 300);

        try {
            if (! $this->cache->add('vault.read.'.$id.'.'.$component, 1, $window)) {
                return;
            }

            VaultSecret::query()->whereKey($id)->toBase()->update(['last_accessed_at' => now()]);
            $this->log($id, $name, 'system', $component, 'read', null);
        } catch (Throwable) {
            // A log failure never blocks a read.
        }
    }

    private function log(?string $id, string $name, string $actorType, string $actor, string $action, ?string $ip): void
    {
        VaultAccessLog::query()->create([
            'secret_id' => $id,
            'secret_name' => $name,
            'actor_type' => $actorType,
            'actor' => $actor,
            'action' => $action,
            'ip' => $ip,
        ]);
    }
}
