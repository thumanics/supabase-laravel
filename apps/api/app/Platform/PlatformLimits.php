<?php

declare(strict_types=1);

namespace App\Platform;

use App\Models\Platform\InstallationSetting;
use App\Models\Platform\PlatformProject;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;
use Throwable;

/**
 * Settings by scope. The settings of a project live in its own database
 * (PlatformSettings, PlatformFeatures); the settings of the installation live
 * in the registry (`installation_settings`) and a project cannot change them.
 * Among them, the limits: a ceiling the project side enforces and cannot
 * raise.
 *
 * - `allowed_features`   list of bricks the project may run (null: all)
 * - `max_storage_bytes`  bytes of stored objects (null: no limit)
 * - `max_users`          accounts of the project (null: no limit)
 *
 * Effective limits of a project: its own row (`projects.limits`) key by key,
 * else the defaults of the installation (`default_limits`), else the
 * configuration (`projects.limits.defaults`).
 */
class PlatformLimits
{
    public const KEYS = ['allowed_features', 'max_storage_bytes', 'max_users'];

    public const DEFAULT_LIMITS = 'default_limits';

    /** Domain new projects get a host under when none is given (`<ref>.<base_domain>`). */
    public const BASE_DOMAIN = 'base_domain';

    public function __construct(private readonly Config $config) {}

    /**
     * @return array{allowed_features: list<string>|null, max_storage_bytes: int|null, max_users: int|null}
     */
    public function defaults(): array
    {
        $stored = $this->setting(self::DEFAULT_LIMITS);

        return $this->fill(is_array($stored) ? $stored : (array) $this->config->get('projects.limits.defaults', []));
    }

    /**
     * @return array{allowed_features: list<string>|null, max_storage_bytes: int|null, max_users: int|null}
     */
    public function effective(PlatformProject $project): array
    {
        $own = is_array($project->limits) ? $project->limits : [];
        $limits = $this->defaults();

        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $own)) {
                $limits[$key] = $own[$key];
            }
        }

        return $this->fill($limits);
    }

    /**
     * Checks limits given by an administrator; only the known keys are kept.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    public function validate(array $input): array
    {
        $clean = [];

        foreach (self::KEYS as $key) {
            if (! array_key_exists($key, $input)) {
                continue;
            }

            $value = $input[$key];

            if ($value === null) {
                $clean[$key] = null;

                continue;
            }

            if ($key === 'allowed_features') {
                if (! is_array($value)) {
                    throw new InvalidArgumentException('allowed_features must be a list of bricks or null.');
                }

                $bricks = array_values(array_unique(array_map(static fn (mixed $brick): string => is_string($brick) ? $brick : '', $value)));

                foreach ($bricks as $brick) {
                    if (! PlatformFeatures::exists($brick)) {
                        throw new InvalidArgumentException('Unknown brick: '.mb_substr($brick, 0, 50).'.');
                    }
                }

                $clean[$key] = $bricks;

                continue;
            }

            if (! is_int($value) || $value < 0) {
                throw new InvalidArgumentException($key.' must be a positive integer or null.');
            }

            $clean[$key] = $value;
        }

        return $clean;
    }

    /**
     * The limits the usage goes over.
     *
     * @param  array<string, mixed>  $limits
     * @param  array{storage_bytes?: int, users?: int}  $usage
     * @return list<string>
     */
    public function exceeded(array $limits, array $usage): array
    {
        $over = [];

        if (is_int($limits['max_storage_bytes'] ?? null) && ($usage['storage_bytes'] ?? 0) > $limits['max_storage_bytes']) {
            $over[] = 'max_storage_bytes';
        }

        if (is_int($limits['max_users'] ?? null) && ($usage['users'] ?? 0) > $limits['max_users']) {
            $over[] = 'max_users';
        }

        return $over;
    }

    public function setting(string $key): mixed
    {
        try {
            $raw = InstallationSetting::query()->whereKey($key)->value('value');
        } catch (Throwable) {
            // Registry not migrated yet (platform:install to run again): no stored setting.
            return null;
        }

        return is_string($raw) ? json_decode($raw, true) : null;
    }

    public function put(string $key, mixed $value, ?string $updatedBy = null): void
    {
        InstallationSetting::query()->updateOrCreate(['key' => $key], [
            'value' => (string) json_encode($value),
            'updated_by' => $updatedBy,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $limits
     * @return array{allowed_features: list<string>|null, max_storage_bytes: int|null, max_users: int|null}
     */
    private function fill(array $limits): array
    {
        $features = $limits['allowed_features'] ?? null;

        return [
            'allowed_features' => is_array($features) ? array_values(array_filter($features, 'is_string')) : null,
            'max_storage_bytes' => is_numeric($limits['max_storage_bytes'] ?? null) ? (int) $limits['max_storage_bytes'] : null,
            'max_users' => is_numeric($limits['max_users'] ?? null) ? (int) $limits['max_users'] : null,
        ];
    }
}
