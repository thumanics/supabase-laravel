<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Models\PlatformSetting;
use App\Models\SmsMessage;
use App\Services\Sms\SmsProviders;
use Illuminate\Contracts\Config\Repository as Config;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * The bricks of the platform (GraphQL, realtime, storage, chat...) an
 * administrator turns on or off from Studio > Modules de la plateforme. Not to
 * be confused with the runtime modules (the `modules` table, admin-composed
 * CRUD screens).
 *
 * Storage and cache are those of PlatformSettings (table platform_settings):
 * - graphql, sync, metrics and alerts reuse the existing `*_enabled` settings
 *   of Studio > Configuration (one source of truth, no duplicate switch);
 * - the other bricks have a `feature_<key>` row, copied into `features.<key>`
 *   (and, when the package has one, into its own `enabled` flag) by
 *   PlatformSettings::apply() on every request and at console boot.
 *
 * Off means: the route middleware `feature:<key>` answers 404 on the next
 * request (no restart), the scheduled commands skip, the menu entries leave
 * /api/user-menus and the front hides the links. Data is never deleted. The
 * authentication switches (SMS, passkeys, SSO) stay in AuthSettings: they are
 * only read here. A brick is on by default.
 */
class PlatformFeatures
{
    public const ROW_PREFIX = 'feature_';

    public const AUTH_SCREEN = '/index/studio/ops/auth-settings';

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $catalogue = null;

    /** @var array<string, mixed> package flag before the brick was turned off, per key */
    private array $originals = [];

    public function __construct(
        private readonly Config $config,
        private readonly PlatformSettings $settings,
    ) {}

    /**
     * Every switchable brick: key => definition.
     *
     * - `setting`: registry key of PlatformSettings that holds the state (or
     *   null: a `feature_<key>` row), `flag`: config key of the package's own
     *   switch (or null)
     * - `requires`: bricks that must be on, `soft`: bricks it works better with
     * - `menus`: sidebar slugs hidden while it is off, `route`: its own screen
     * - `admin_only`: the brick is for administrators (its screens and routes
     *   are in the `role:admin` group); the others serve every signed-in role
     *
     * @return array<string, array<string, mixed>>
     */
    public static function catalogue(): array
    {
        if (self::$catalogue !== null) {
            return self::$catalogue;
        }

        $brick = static fn (?string $setting, ?string $flag, array $menus, ?string $route, array $requires = [], array $soft = [], string $icon = 'extension', bool $adminOnly = false): array => [
            'setting' => $setting,
            'flag' => $flag,
            'menus' => $menus,
            'route' => $route,
            'requires' => $requires,
            'soft' => $soft,
            'icon' => $icon,
            'admin_only' => $adminOnly,
        ];

        return self::$catalogue = [
            'graphql' => $brick('graphql_enabled', 'graphql.enabled', [], null, icon: 'account_tree'),
            'realtime' => $brick(null, 'realtime.enabled', ['studio-realtime'], '/index/studio/realtime', icon: 'bolt'),
            'storage' => $brick(null, null, ['studio-storage'], '/index/studio/storage', icon: 'folder_open'),
            'vector' => $brick(null, 'vector.enabled', ['studio-vector'], '/index/studio/vector', icon: 'hub', adminOnly: true),
            'cron' => $brick(null, 'cron.enabled', ['studio-cron'], '/index/studio/ops/cron', icon: 'schedule', adminOnly: true),
            'webhooks' => $brick(null, 'webhooks.enabled', ['studio-webhooks'], '/index/studio/ops/webhooks', icon: 'link', adminOnly: true),
            'chat' => $brick(null, null, ['chat'], '/index/chat', ['realtime', 'storage'], icon: 'forum'),
            'sync' => $brick('sync_enabled', 'sync.enabled', ['offline-sync'], '/index/settings/sync', [], ['realtime'], 'sync'),
            'log_drains' => $brick(null, 'studio.log_drains.enabled', ['studio-log-drains'], '/index/studio/log-drains', icon: 'output', adminOnly: true),
            'metrics' => $brick('metrics_enabled', 'studio.reports.enabled', ['studio-reports'], '/index/studio/reports', icon: 'monitoring', adminOnly: true),
            'alerts' => $brick('alerts_enabled', 'studio.alerts.enabled', ['studio-alerts'], '/index/studio/alerts', ['metrics'], icon: 'notifications_active', adminOnly: true),
        ];
    }

    /**
     * Always on, not switchable.
     *
     * @return list<string>
     */
    public static function core(): array
    {
        return ['rest', 'auth', 'rls', 'studio'];
    }

    /**
     * The switches of packages/auth: shown here, changed in Authentication.
     *
     * @return array<string, string> brick key => AuthSettings key
     */
    public static function authSwitches(): array
    {
        return [
            'sms_signin' => AuthSettings::SMS_ENABLED,
            'passkeys' => AuthSettings::PASSKEYS_ENABLED,
            'sso' => AuthSettings::SSO_ENABLED,
        ];
    }

    /**
     * The brick whose switch hides this sidebar entry, if any.
     */
    public static function brickOfMenu(string $slug): ?string
    {
        foreach (self::catalogue() as $key => $def) {
            if (in_array($slug, $def['menus'], true)) {
                return $key;
            }
        }

        return null;
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::catalogue());
    }

    /**
     * Copies the stored `feature_*` rows into the config. Called by
     * PlatformSettings::apply(); the bricks that reuse a Configuration
     * setting are already applied by it.
     *
     * @param  array<string, string|null>  $rows
     */
    public function apply(array $rows): void
    {
        foreach (self::catalogue() as $key => $def) {
            if ($def['setting'] !== null) {
                continue;
            }

            $on = ! array_key_exists(self::ROW_PREFIX.$key, $rows)
                || filter_var(json_decode((string) $rows[self::ROW_PREFIX.$key], true), FILTER_VALIDATE_BOOLEAN);

            $this->config->set('features.'.$key, $on);

            if ($def['flag'] === null) {
                continue;
            }

            if (! $on) {
                if (! array_key_exists($key, $this->originals)) {
                    $this->originals[$key] = $this->config->get((string) $def['flag']);
                }
                $this->config->set((string) $def['flag'], false);
            } elseif (array_key_exists($key, $this->originals)) {
                $this->config->set((string) $def['flag'], $this->originals[$key]);
                unset($this->originals[$key]);
            }
        }
    }

    /**
     * Is the brick on for this request? A core brick always is; an unknown
     * key too (nothing to gate).
     */
    public function enabled(string $key): bool
    {
        $def = self::catalogue()[$key] ?? null;

        if ($def === null) {
            return true;
        }

        if ($def['setting'] !== null) {
            return (bool) $this->config->get((string) $def['flag'], true);
        }

        return (bool) $this->config->get('features.'.$key, true);
    }

    /**
     * The keys of the bricks that are on.
     *
     * @return list<string>
     */
    public function enabledKeys(): array
    {
        return array_values(array_filter(array_keys(self::catalogue()), fn (string $key): bool => $this->enabled($key)));
    }

    /**
     * Sidebar slugs to hide because their brick is off.
     *
     * @return list<string>
     */
    public function hiddenMenuSlugs(): array
    {
        $hidden = [];

        foreach (self::catalogue() as $key => $def) {
            if (! $this->enabled($key)) {
                $hidden = array_merge($hidden, (array) $def['menus']);
            }
        }

        return array_values(array_unique($hidden));
    }

    /**
     * Every brick that needs $key, directly or not, and is on.
     *
     * @return list<string>
     */
    public function enabledDependents(string $key): array
    {
        return array_values(array_filter($this->dependents($key), fn (string $dependent): bool => $this->enabled($dependent)));
    }

    /**
     * Every brick that needs $key, directly or not.
     *
     * @return list<string>
     */
    public function dependents(string $key): array
    {
        $found = [];
        $queue = [$key];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach (self::catalogue() as $other => $def) {
                if (in_array($current, $def['requires'], true) && ! in_array($other, $found, true)) {
                    $found[] = $other;
                    $queue[] = $other;
                }
            }
        }

        return $found;
    }

    /**
     * Every brick $key needs, directly or not.
     *
     * @return list<string>
     */
    public function requirements(string $key): array
    {
        $found = [];
        $queue = [$key];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ((array) (self::catalogue()[$current]['requires'] ?? []) as $required) {
                if (! in_array($required, $found, true)) {
                    $found[] = $required;
                    $queue[] = $required;
                }
            }
        }

        return $found;
    }

    /**
     * Turns a brick on or off, with the bricks that depend on it (off) or
     * that it needs (on) when $cascade is set; otherwise those make it fail.
     *
     * @return list<string> the keys whose state changed
     *
     * @throws FeatureConflict
     */
    public function switch(string $key, bool $enabled, bool $cascade = false, ?int $updatedBy = null): array
    {
        $related = $enabled
            ? array_values(array_filter($this->requirements($key), fn (string $other): bool => ! $this->enabled($other)))
            : $this->enabledDependents($key);

        if ($related !== [] && ! $cascade) {
            throw new FeatureConflict($enabled ? FeatureConflict::REQUIRES : FeatureConflict::DEPENDENTS, $related);
        }

        $targets = array_values(array_filter(
            array_merge([$key], $related),
            fn (string $other): bool => $this->enabled($other) !== $enabled,
        ));

        $values = [];
        foreach ($targets as $target) {
            $setting = self::catalogue()[$target]['setting'];

            if ($setting !== null) {
                $values[(string) $setting] = $enabled;
            } else {
                PlatformSetting::query()->updateOrCreate(
                    ['key' => self::ROW_PREFIX.$target],
                    ['value' => (string) json_encode($enabled), 'updated_by' => $updatedBy],
                );
            }
        }

        if ($values !== []) {
            $this->settings->update($values, [], [], $updatedBy);
        } else {
            $this->settings->flush();
            $this->settings->apply();
        }

        return $targets;
    }

    /**
     * The screen: every brick (switchable, authentication switches, core).
     *
     * @return list<array<string, mixed>>
     */
    public function describe(): array
    {
        $items = [];

        foreach (self::catalogue() as $key => $def) {
            $items[] = [
                'key' => $key,
                'kind' => 'brick',
                'enabled' => $this->enabled($key),
                'locked' => $this->lockedByEnvironment($key),
                'requires' => $def['requires'],
                'soft' => $def['soft'],
                'dependents' => $this->dependents($key),
                'menus' => $def['menus'],
                'route' => $def['route'],
                'icon' => $def['icon'],
                'admin_only' => $def['admin_only'],
                'link' => null,
                'detail' => null,
            ];
        }

        $auth = app(AuthSettings::class);
        $icons = ['sms_signin' => 'sms', 'passkeys' => 'fingerprint', 'sso' => 'badge'];

        foreach (self::authSwitches() as $key => $authKey) {
            $items[] = [
                'key' => $key,
                'kind' => 'auth',
                'enabled' => (bool) $auth->get($authKey),
                'locked' => false,
                'requires' => [],
                'soft' => [],
                'dependents' => [],
                'menus' => [],
                'route' => null,
                'icon' => $icons[$key],
                'admin_only' => false,
                'link' => self::AUTH_SCREEN,
                'detail' => $key === 'sms_signin' ? $this->smsDetail() : null,
            ];
        }

        foreach (self::core() as $key) {
            $items[] = [
                'key' => $key,
                'kind' => 'core',
                'enabled' => true,
                'locked' => false,
                'requires' => [],
                'soft' => [],
                'dependents' => [],
                'menus' => [],
                'route' => null,
                'icon' => ['rest' => 'api', 'auth' => 'lock', 'rls' => 'policy', 'studio' => 'dashboard_customize'][$key],
                'admin_only' => false,
                'link' => null,
                'detail' => null,
            ];
        }

        return $items;
    }

    /**
     * What the SMS sign-in switch shows besides its state (read only, from the
     * log: no provider is called): the providers in order with their
     * credentials, and the messages of the last 24 hours. The details are in
     * Studio > SMS.
     *
     * @return array{providers: list<array{name: string, configured: bool}>, sent_24h: int, delivered_24h: int, failed_24h: int, screen: string}
     */
    private function smsDetail(): array
    {
        $providers = app(SmsProviders::class);
        $counts = [];

        try {
            $counts = SmsMessage::query()->since(now()->subDay())->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
        } catch (\Throwable) {
            // The log is not migrated yet.
        }

        return [
            'providers' => array_map(static fn (string $name): array => ['name' => $name, 'configured' => $providers->configured($name)], $providers->order()),
            'sent_24h' => (int) ($counts[SmsMessage::SENT] ?? 0),
            'delivered_24h' => (int) ($counts[SmsMessage::DELIVERED] ?? 0),
            'failed_24h' => (int) ($counts[SmsMessage::FAILED] ?? 0),
            'screen' => '/index/studio/sms',
        ];
    }

    /**
     * On for the administrator, yet the package's own flag (.env) is false
     * and wins: the brick does nothing until the environment is changed.
     */
    private function lockedByEnvironment(string $key): bool
    {
        $def = self::catalogue()[$key];

        if ($def['setting'] !== null) {
            return false;
        }

        return $this->enabled($key)
            && $def['flag'] !== null
            && ! (bool) $this->config->get((string) $def['flag'], true);
    }
}
