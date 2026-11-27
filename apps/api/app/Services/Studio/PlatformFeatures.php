<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Models\PlatformSetting;
use App\Models\SmsMessage;
use App\Services\Sms\SmsProviders;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use Throwable;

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
 * Each brick has an audience, its state: `all` (every signed-in role),
 * `admins` (administrators only: the cut-for-users-while-it-is-fixed state)
 * or `off` (nobody, data kept). A brick that is an admin screen by nature
 * (`admin_only`) offers `admins` and `off`; its `all` is `admins`. The state is
 * the JSON text of the row `feature_<key>`; the rows written before the states
 * existed hold a boolean (true: the default open state of the brick, false:
 * `off`) and are still read. A brick reusing a Configuration setting is `off`
 * exactly when that setting is false. A brick is never more open than the
 * bricks it requires.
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

    public const ALL = 'all';

    public const ADMINS = 'admins';

    public const OFF = 'off';

    /** From the most open to the closed one. */
    public const STATES = [self::ALL, self::ADMINS, self::OFF];

    public const AUTH_SCREEN = '/index/studio/ops/auth-settings';

    /** Bricks with no screen of their own: the tab of Studio > Configuration that sets them. */
    public const SETTINGS_TABS = ['graphql' => 'graphql', 'ai_assistant' => 'ai'];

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
            'metrics' => $brick('metrics_enabled', 'studio.reports.enabled', ['studio-reports'], '/index/studio/reports', icon: 'query_stats', adminOnly: true),
            'payments' => $brick(null, null, ['studio-payments'], '/index/studio/payments', icon: 'payments'),
            'accounting' => $brick(null, null, ['studio-accounting'], '/index/studio/accounting', icon: 'account_balance', adminOnly: true),
            'alerts' => $brick('alerts_enabled', 'studio.alerts.enabled', ['studio-alerts'], '/index/studio/alerts', ['metrics'], icon: 'notifications_active', adminOnly: true),
            'ai_assistant' => $brick('ai_enabled', 'studio.ai.enabled', [], null, icon: 'auto_awesome', adminOnly: true),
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

    public static function isAdminOnly(string $key): bool
    {
        return (bool) (self::catalogue()[$key]['admin_only'] ?? false);
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::catalogue());
    }

    /**
     * Copies the stored `feature_*` rows into the config. Called by
     * PlatformSettings::apply(); the bricks that reuse a Configuration
     * setting are already applied by it. The package flag is cut only by
     * `off`: `admins` keeps the brick running (jobs, schedule, sockets).
     *
     * @param  array<string, string|null>  $rows
     */
    public function apply(array $rows): void
    {
        self::cutForbidden($this->config);

        foreach (self::catalogue() as $key => $def) {
            if ($def['setting'] !== null) {
                // The Configuration setting was applied just before: a brick
                // the platform does not allow stays cut whatever it says.
                if ($def['flag'] !== null && ! $this->allowedByPlatform($key)) {
                    $this->config->set((string) $def['flag'], false);
                }

                continue;
            }

            // Cut by the platform (cutForbidden): not a choice of the project
            // to remember and put back, the flag returns when the project is left.
            if (! $this->allowedByPlatform($key)) {
                continue;
            }

            $on = $this->stateFromRows($key, $rows) !== self::OFF;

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
     * Cuts the bricks the platform does not allow the project being served
     * (limit `allowed_features`, from the registry): their `features.<key>`
     * and their package flag. Reads nothing but the configuration, so it
     * holds when the settings of the project cannot be read or applied.
     */
    public static function cutForbidden(Config $config): void
    {
        $allowed = $config->get('projects.current_limits.allowed_features');

        if (! is_array($allowed)) {
            return;
        }

        foreach (self::catalogue() as $key => $def) {
            if (in_array($key, $allowed, true)) {
                continue;
            }

            $config->set('features.'.$key, false);

            if ($def['flag'] !== null) {
                $config->set((string) $def['flag'], false);
            }
        }
    }

    /**
     * The audience of the brick for this request: all, admins or off. A core
     * brick or an unknown key is open to all (nothing to gate).
     */
    public function state(string $key): string
    {
        return isset(self::catalogue()[$key]) ? $this->stateFromRows($key, $this->settings->rows()) : self::ALL;
    }

    /**
     * The states the brick offers, most open first.
     *
     * @return list<string>
     */
    public static function statesOf(string $key): array
    {
        return ((bool) (self::catalogue()[$key]['admin_only'] ?? false)) ? [self::ADMINS, self::OFF] : self::STATES;
    }

    /**
     * The state as the brick can hold it: `all` of an admin screen is `admins`.
     */
    public static function normalize(string $key, string $state): string
    {
        return $state === self::ALL && (bool) (self::catalogue()[$key]['admin_only'] ?? false) ? self::ADMINS : $state;
    }

    /**
     * The state a legacy on/off switch means.
     */
    public static function fromBoolean(string $key, bool $enabled): string
    {
        return $enabled ? self::normalize($key, self::ALL) : self::OFF;
    }

    /**
     * Openness of a state, to compare: all 2, admins 1, off 0.
     */
    public static function rank(string $state): int
    {
        return match ($state) {
            self::ALL => 2,
            self::ADMINS => 1,
            default => 0,
        };
    }

    /**
     * Is the brick running (not off)? The scheduler, the package flags and
     * the dependencies ask this; who may reach it is availableTo().
     */
    public function enabled(string $key): bool
    {
        return $this->state($key) !== self::OFF;
    }

    /**
     * May this caller use the brick: everyone when `all`, administrators when
     * `admins`, nobody when `off`.
     */
    public function availableTo(string $key, bool $administrator): bool
    {
        return match ($this->state($key)) {
            self::ALL => true,
            self::ADMINS => $administrator,
            default => false,
        };
    }

    /**
     * Is the caller an administrator (Sanctum guard: session, JWT or token)?
     * Any error means no, like EnforceMaintenance.
     */
    public static function isAdministrator(Request $request): bool
    {
        try {
            $user = $request->user('sanctum');

            return $user !== null && method_exists($user, 'hasRole') && $user->hasRole(RoleFeaturePreview::ADMIN_ROLE);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The keys of the bricks that are not off.
     *
     * @return list<string>
     */
    public function enabledKeys(): array
    {
        return array_values(array_filter(array_keys(self::catalogue()), fn (string $key): bool => $this->enabled($key)));
    }

    /**
     * The keys of the bricks this kind of caller may use.
     *
     * @return list<string>
     */
    public function availableKeys(bool $administrator): array
    {
        return array_values(array_filter(array_keys(self::catalogue()), fn (string $key): bool => $this->availableTo($key, $administrator)));
    }

    /**
     * The state of every brick (for the administrators only).
     *
     * @return array<string, string>
     */
    public function states(): array
    {
        $states = [];

        foreach (array_keys(self::catalogue()) as $key) {
            $states[$key] = $this->state($key);
        }

        return $states;
    }

    /**
     * Sidebar slugs to hide from this kind of caller.
     *
     * @return list<string>
     */
    public function hiddenMenuSlugs(bool $administrator = false): array
    {
        $hidden = [];

        foreach (self::catalogue() as $key => $def) {
            if (! $this->availableTo($key, $administrator)) {
                $hidden = array_merge($hidden, (array) $def['menus']);
            }
        }

        return array_values(array_unique($hidden));
    }

    /**
     * May the project run this brick at all? The platform can cap the bricks
     * of a project (limit `allowed_features`, set by ProjectContext): a brick
     * outside the list is off whatever the project stored. No limit (single
     * mode, the installation by default): everything is allowed.
     */
    public function allowedByPlatform(string $key): bool
    {
        $allowed = $this->config->get('projects.current_limits.allowed_features');

        return ! is_array($allowed) || in_array($key, $allowed, true);
    }

    /**
     * @param  array<string, string|null>  $rows
     */
    private function stateFromRows(string $key, array $rows): string
    {
        if (! $this->allowedByPlatform($key)) {
            return self::OFF;
        }

        $def = self::catalogue()[$key];
        $open = self::normalize($key, self::ALL);
        $stored = $this->decodeRow($rows[self::ROW_PREFIX.$key] ?? null);

        if ($def['setting'] !== null) {
            // The Configuration setting is the switch: off exactly when false.
            if (! (bool) $this->config->get((string) $def['flag'], true)) {
                return self::OFF;
            }

            return in_array($stored, [self::ALL, self::ADMINS], true) ? self::normalize($key, (string) $stored) : $open;
        }

        return match ($stored) {
            null, 'on' => $open,
            self::OFF => self::OFF,
            default => self::normalize($key, $stored),
        };
    }

    /**
     * all | admins | off from the stored text, `on` for a legacy `true`, null
     * for no row or one that means nothing.
     */
    private function decodeRow(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $value = json_decode($raw, true);

        if (is_string($value) && in_array($value, self::STATES, true)) {
            return $value;
        }

        if (is_bool($value)) {
            return $value ? 'on' : self::OFF;
        }

        return null;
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
     * Gives a brick a state. A brick is never more open than what it
     * requires: opening it raises the bricks it needs, closing it lowers the
     * bricks that need it, when $cascade is set; otherwise those make it fail.
     *
     * @return array<string, array{from: string, to: string}> what changed, per brick
     *
     * @throws FeatureConflict
     */
    public function switch(string $key, string $state, bool $cascade = false, ?int $updatedBy = null): array
    {
        $state = self::normalize($key, $state);
        $raise = [];
        $lower = [];

        foreach ($this->requirements($key) as $required) {
            $target = self::normalize($required, $state);

            if (self::rank($this->state($required)) < self::rank($target)) {
                $raise[$required] = $target;
            }
        }

        foreach ($this->dependents($key) as $dependent) {
            if (self::rank($this->state($dependent)) > self::rank($state)) {
                $lower[$dependent] = self::normalize($dependent, $state);
            }
        }

        $related = $raise + $lower;

        $refused = array_values(array_filter(
            $state === self::OFF ? [] : [$key, ...array_keys($raise)],
            fn (string $brick): bool => ! $this->allowedByPlatform($brick),
        ));

        if ($refused !== []) {
            throw new FeatureConflict(FeatureConflict::PLATFORM, $refused);
        }

        if ($related !== [] && ! $cascade) {
            throw new FeatureConflict($raise !== [] ? FeatureConflict::REQUIRES : FeatureConflict::DEPENDENTS, array_keys($related));
        }

        $changes = [];
        foreach ([$key => $state] + $related as $target => $to) {
            $from = $this->state($target);

            if ($from !== $to) {
                $changes[$target] = ['from' => $from, 'to' => $to];
            }
        }

        $values = [];
        foreach ($changes as $target => $change) {
            $setting = self::catalogue()[$target]['setting'];

            if ($setting !== null) {
                $values[(string) $setting] = $change['to'] !== self::OFF;

                if ($change['to'] === self::OFF) {
                    // The Configuration setting says it: no second source of truth.
                    PlatformSetting::query()->where('key', self::ROW_PREFIX.$target)->delete();

                    continue;
                }
            }

            PlatformSetting::query()->updateOrCreate(
                ['key' => self::ROW_PREFIX.$target],
                ['value' => (string) json_encode($change['to']), 'updated_by' => $updatedBy],
            );
        }

        $this->settings->flush();

        if ($values !== []) {
            $this->settings->update($values, [], [], $updatedBy);
        }

        $this->settings->flush();
        $this->settings->apply();

        return $changes;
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
                'state' => $this->state($key),
                'states' => self::statesOf($key),
                'locked' => $this->lockedByEnvironment($key),
                'allowed' => $this->allowedByPlatform($key),
                'requires' => $def['requires'],
                'soft' => $def['soft'],
                'dependents' => $this->dependents($key),
                'menus' => $def['menus'],
                'route' => $def['route'],
                'settings_tab' => self::SETTINGS_TABS[$key] ?? null,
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
                'state' => $auth->get($authKey) ? self::ALL : self::OFF,
                'states' => [],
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
                'state' => self::ALL,
                'states' => [],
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
        } catch (Throwable) {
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
