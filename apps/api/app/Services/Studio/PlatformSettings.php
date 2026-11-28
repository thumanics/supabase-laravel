<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Models\PlatformSetting;
use App\Services\Vault\Vault;
use GraphQL\Validator\Rules\DisableIntrospection;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * The platform settings an administrator changes from Studio > Configuration
 * instead of the .env, the generalisation of the auth settings
 * (SupabaseLaravel\Auth\Settings\AuthSettings).
 *
 * Every managed key is declared once in registry(): its group, the config key
 * that holds its default (itself read from the .env) and receives the
 * effective value, its type, its limits and when a change is honoured. A
 * value stored in platform_settings overrides the default; the stored rows
 * are cached (default store) and copied into the config by apply(): on every
 * request of the `api` group (ApplyPlatformSettings) and once at boot of a
 * console process (scheduler, queue workers), so a change is honoured without
 * a deployment.
 *
 * Secrets are encrypted with the application key, never returned by any
 * endpoint (only `configured`), and a secret that is submitted empty keeps its
 * stored value; clearing one is explicit and stores an empty override (reset
 * gives the .env value back).
 *
 * Whatever goes wrong while reading (table not migrated, database or cache
 * unreachable, a secret that cannot be decrypted) leaves the defaults in
 * place: apply() never throws.
 *
 * Registry mode: the administrator of a hosted project is a tenant, and the
 * keys of RESERVED say where the SERVER may connect. In a project that is
 * not the installation (ProjectContext sets `projects.reserved_settings`)
 * an override of them is never applied, stored nor shown as editable: the
 * value of the configuration files (the .env of the platform) stays, as for
 * a project that stored nothing.
 */
class PlatformSettings
{
    public const TABLE = 'platform_settings';

    public const CACHE_KEY = 'studio.platform-settings';

    public const CACHE_TTL = 300;

    /** Honoured by the next request. */
    public const EFFECT_REQUEST = 'request';

    /** Honoured by the next tick of the scheduler (a process that boots every minute). */
    public const EFFECT_SCHEDULER = 'scheduler';

    /** Read once at boot (routes, workers): needs a restart. */
    public const EFFECT_RESTART = 'restart';

    public const METRICS_TOKEN = 'metrics_token';

    public const SMS_SIGNING_KEY = 'sms_webhook_signing_key';

    /**
     * Keys that widen what the server reaches on the network (private
     * networks for the log drains and every address checked by the same
     * guard, the address of the SMS gateway, the address of the AI
     * provider): the installation's only. Every `url` key belongs here.
     *
     * @var list<string>
     */
    public const RESERVED = ['log_drains_allow_private', 'sms_gateway_url', 'ai_base_url'];

    /** @var list<string> */
    public const GROUPS = ['captcha', 'sms', 'backups', 'graphql', 'sync', 'metrics', 'log_drains', 'sql', 'rest', 'cron', 'alerts', 'payments', 'security', 'ai'];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $registry = null;

    /** @var array<string, mixed> config value before an override, per key */
    private array $originals = [];

    public function __construct(
        private readonly Config $config,
        private readonly Cache $cache,
    ) {}

    /**
     * The registry: key => definition.
     *
     * - `group`, `config` (config key), `type` (bool, int, string, enum, time,
     *   email, url, secret), `label` (i18n key), `effect` (EFFECT_*)
     * - `nullable`, `min`, `max`, `values` (enum) and `rules` (extra validation)
     *
     * @return array<string, array<string, mixed>>
     */
    public static function registry(): array
    {
        if (self::$registry !== null) {
            return self::$registry;
        }

        $request = self::EFFECT_REQUEST;
        $scheduler = self::EFFECT_SCHEDULER;
        $restart = self::EFFECT_RESTART;

        $items = [
            // Captcha: the switch and the provider live in Authentication.
            'captcha_site_key' => ['captcha', 'supabase-auth.captcha.site_key', 'string', $request],
            'captcha_secret' => ['captcha', 'supabase-auth.captcha.secret', 'secret', $request],
            'captcha_pow_maxnumber' => ['captcha', 'supabase-auth.captcha.pow.maxnumber', 'int', $request, ['min' => 1000, 'max' => 10000000]],
            'captcha_pow_ttl' => ['captcha', 'supabase-auth.captcha.pow.ttl_seconds', 'int', $request, ['min' => 30, 'max' => 3600]],
            'captcha_fail_open' => ['captcha', 'supabase-auth.captcha.fail_open', 'bool', $request],

            // SMS gateway (Android) and Twilio.
            'sms_gateway_url' => ['sms', 'supabase-auth.sms.android_gateway.url', 'url', $request],
            'sms_gateway_path' => ['sms', 'supabase-auth.sms.android_gateway.path', 'string', $request, ['rules' => ['regex:#^/[A-Za-z0-9/_.~-]*$#']]],
            'sms_gateway_username' => ['sms', 'supabase-auth.sms.android_gateway.username', 'string', $request],
            'sms_gateway_password' => ['sms', 'supabase-auth.sms.android_gateway.password', 'secret', $request],
            'sms_gateway_sim' => ['sms', 'supabase-auth.sms.android_gateway.sim_number', 'int', $request, ['min' => 1, 'max' => 3]],
            'sms_twilio_account_sid' => ['sms', 'supabase-auth.sms.twilio.account_sid', 'string', $request, ['rules' => ['regex:/^[A-Za-z0-9]{1,64}$/']]],
            'sms_twilio_auth_token' => ['sms', 'supabase-auth.sms.twilio.auth_token', 'secret', $request],
            'sms_twilio_from' => ['sms', 'supabase-auth.sms.twilio.from', 'string', $request, ['rules' => ['regex:/^\+?[0-9]{3,20}$/']]],
            'sms_twilio_messaging_service_sid' => ['sms', 'supabase-auth.sms.twilio.messaging_service_sid', 'string', $request, ['rules' => ['regex:/^[A-Za-z0-9]{1,64}$/']]],
            'sms_providers' => ['sms', 'studio.sms.providers', 'string', $request, ['rules' => ['regex:/^(android_gateway|twilio|log)(,(android_gateway|twilio|log))*$/']]],
            'sms_global_hourly_cap' => ['sms', 'studio.sms.global_hourly_cap', 'int', $request, ['min' => 0, 'max' => 100000]],
            'sms_retention_days' => ['sms', 'studio.sms.retention_days', 'int', $scheduler, ['min' => 1, 'max' => 365]],
            self::SMS_SIGNING_KEY => ['sms', 'studio.sms.webhook_signing_key', 'secret', $request],

            // Backups (the schedule is read by routes/console.php at every tick).
            'backup_schedule_enabled' => ['backups', 'backup.schedule.enabled', 'bool', $scheduler],
            'backup_run_at' => ['backups', 'backup.schedule.run_at', 'time', $scheduler, ['nullable' => false]],
            'backup_clean_at' => ['backups', 'backup.schedule.clean_at', 'time', $scheduler, ['nullable' => false]],
            'backup_keep_all_days' => ['backups', 'backup.cleanup.default_strategy.keep_all_backups_for_days', 'int', $scheduler, ['min' => 0, 'max' => 3650]],
            'backup_keep_daily_days' => ['backups', 'backup.cleanup.default_strategy.keep_daily_backups_for_days', 'int', $scheduler, ['min' => 0, 'max' => 3650]],
            'backup_keep_weekly_weeks' => ['backups', 'backup.cleanup.default_strategy.keep_weekly_backups_for_weeks', 'int', $scheduler, ['min' => 0, 'max' => 520]],
            'backup_keep_monthly_months' => ['backups', 'backup.cleanup.default_strategy.keep_monthly_backups_for_months', 'int', $scheduler, ['min' => 0, 'max' => 120]],
            'backup_keep_yearly_years' => ['backups', 'backup.cleanup.default_strategy.keep_yearly_backups_for_years', 'int', $scheduler, ['min' => 0, 'max' => 50]],
            'backup_max_megabytes' => ['backups', 'backup.cleanup.default_strategy.delete_oldest_backups_when_using_more_megabytes_than', 'int', $scheduler, ['min' => 1, 'max' => 100000000]],
            'backup_notification_email' => ['backups', 'backup.notifications.mail.to', 'email', $scheduler],
            'backup_only_db' => ['backups', 'backup.schedule.only_db', 'bool', $scheduler],
            'backup_archive_password' => ['backups', 'backup.backup.password', 'secret', $scheduler],

            // GraphQL.
            'graphql_enabled' => ['graphql', 'graphql.enabled', 'bool', $restart],
            'graphql_introspection' => ['graphql', 'graphql.introspection', 'bool', $request],
            'graphql_max_depth' => ['graphql', 'graphql.max_depth', 'int', $request, ['min' => 0, 'max' => 200]],
            'graphql_max_complexity' => ['graphql', 'graphql.max_complexity', 'int', $request, ['min' => 0, 'max' => 1000000]],
            'graphql_rate_limit' => ['graphql', 'graphql.rate_limit', 'int', $request, ['min' => 1, 'max' => 1000000]],

            // Offline sync.
            'sync_enabled' => ['sync', 'sync.enabled', 'bool', $restart],
            'sync_push_enabled' => ['sync', 'sync.push.enabled', 'bool', $restart],
            'sync_rate_limit' => ['sync', 'sync.rate_limit', 'int', $request, ['min' => 1, 'max' => 1000000]],
            'sync_push_rate_limit' => ['sync', 'sync.push.rate_limit', 'int', $request, ['min' => 1, 'max' => 1000000]],
            'sync_reserve_rate_limit' => ['sync', 'sync.reserve.rate_limit', 'int', $request, ['min' => 1, 'max' => 1000000]],
            'sync_push_max_ledger_rows' => ['sync', 'sync.push.max_ledger_rows_per_user', 'int', $request, ['min' => 100, 'max' => 100000000]],
            'sync_retention_days' => ['sync', 'sync.retention_days', 'int', $scheduler, ['min' => 1, 'max' => 3650]],
            'sync_push_retention_days' => ['sync', 'sync.push.retention_days', 'int', $scheduler, ['min' => 1, 'max' => 3650]],
            'sync_reserve_ttl_days' => ['sync', 'sync.reserve.ttl_days', 'int', $request, ['min' => 1, 'max' => 3650]],

            // Metrics (Reports and Prometheus).
            'metrics_enabled' => ['metrics', 'studio.reports.enabled', 'bool', $request],
            'metrics_retention_days' => ['metrics', 'studio.reports.retention_days', 'int', $scheduler, ['min' => 1, 'max' => 365]],
            self::METRICS_TOKEN => ['metrics', 'studio.reports.token', 'secret', $request],

            // Log drains (the drains themselves are managed in their own screen).
            'log_drains_allow_private' => ['log_drains', 'studio.log_drains.allow_private_networks', 'bool', $request],
            'log_drains_buffer_max' => ['log_drains', 'studio.log_drains.buffer_max', 'int', $scheduler, ['min' => 100, 'max' => 100000000]],

            // SQL console, Data API, cron.
            'sql_max_rows' => ['sql', 'studio.sql.max_rows', 'int', $request, ['min' => 1, 'max' => 10000]],
            'sql_timeout_ms' => ['sql', 'studio.sql.timeout_ms', 'int', $request, ['min' => 100, 'max' => 120000]],
            'rest_read_primary_after_write_seconds' => ['rest', 'rest.read_primary_after_write_seconds', 'int', $request, ['min' => 0, 'max' => 3600]],
            'cron_retention_days' => ['cron', 'cron.retention_days', 'int', $scheduler, ['min' => 1, 'max' => 3650]],

            // Alerts (the rules, channels and silences are managed in their own screen).
            'alerts_enabled' => ['alerts', 'studio.alerts.enabled', 'bool', $scheduler],
            'alerts_retention_days' => ['alerts', 'studio.alerts.retention_days', 'int', $scheduler, ['min' => 1, 'max' => 3650]],

            // Mobile money payments (Wave, Orange Money, MTN MoMo). The endpoints are fixed per mode in the code.
            'payments_enabled_providers' => ['payments', 'payments.enabled_providers', 'string', $request, ['nullable' => false, 'rules' => ['regex:/^(wave|orange_money|mtn_momo)(,(wave|orange_money|mtn_momo))*$/']]],
            'payments_ttl_minutes' => ['payments', 'payments.ttl_minutes', 'int', $scheduler, ['min' => 1, 'max' => 1440]],
            'payments_create_per_hour' => ['payments', 'payments.create_per_hour', 'int', $request, ['min' => 1, 'max' => 10000]],
            'payments_wave_mode' => ['payments', 'payments.wave.mode', 'enum', $request, ['nullable' => false, 'values' => ['test', 'production']]],
            'payments_wave_api_key' => ['payments', 'payments.wave.api_key', 'secret', $request],
            'payments_wave_webhook_secret' => ['payments', 'payments.wave.webhook_secret', 'secret', $request],
            'payments_wave_min_amount' => ['payments', 'payments.wave.min_amount', 'int', $request, ['min' => 0, 'max' => 1000000000]],
            'payments_wave_max_amount' => ['payments', 'payments.wave.max_amount', 'int', $request, ['min' => 0, 'max' => 1000000000]],
            'payments_orange_mode' => ['payments', 'payments.orange_money.mode', 'enum', $request, ['nullable' => false, 'values' => ['test', 'production']]],
            'payments_orange_client_id' => ['payments', 'payments.orange_money.client_id', 'string', $request, ['rules' => ['regex:/^[A-Za-z0-9_-]{1,128}$/']]],
            'payments_orange_client_secret' => ['payments', 'payments.orange_money.client_secret', 'secret', $request],
            'payments_orange_merchant_key' => ['payments', 'payments.orange_money.merchant_key', 'secret', $request],
            'payments_orange_country' => ['payments', 'payments.orange_money.country', 'string', $request, ['rules' => ['regex:/^[a-z]{2,3}$/']]],
            'payments_orange_min_amount' => ['payments', 'payments.orange_money.min_amount', 'int', $request, ['min' => 0, 'max' => 1000000000]],
            'payments_orange_max_amount' => ['payments', 'payments.orange_money.max_amount', 'int', $request, ['min' => 0, 'max' => 1000000000]],
            'payments_mtn_mode' => ['payments', 'payments.mtn_momo.mode', 'enum', $request, ['nullable' => false, 'values' => ['test', 'production']]],
            'payments_mtn_subscription_key' => ['payments', 'payments.mtn_momo.subscription_key', 'secret', $request],
            'payments_mtn_api_user' => ['payments', 'payments.mtn_momo.api_user', 'string', $request, ['rules' => ['regex:/^[A-Za-z0-9-]{8,64}$/']]],
            'payments_mtn_api_key' => ['payments', 'payments.mtn_momo.api_key', 'secret', $request],
            'payments_mtn_target_environment' => ['payments', 'payments.mtn_momo.target_environment', 'string', $request, ['rules' => ['regex:/^[a-z0-9]{3,32}$/']]],
            'payments_mtn_min_amount' => ['payments', 'payments.mtn_momo.min_amount', 'int', $request, ['min' => 0, 'max' => 1000000000]],
            'payments_mtn_max_amount' => ['payments', 'payments.mtn_momo.max_amount', 'int', $request, ['min' => 0, 'max' => 1000000000]],

            // Studio > Voir en tant que.
            'impersonation_notify_user' => ['security', 'impersonation.notify_user', 'bool', $request],

            // Studio > AI assistant (the key is kept in the vault; the `fake` driver is not offered).
            'ai_enabled' => ['ai', 'studio.ai.enabled', 'bool', $request],
            'ai_driver' => ['ai', 'studio.ai.driver', 'enum', $request, ['values' => ['openai', 'ollama']]],
            'ai_model' => ['ai', 'studio.ai.model', 'string', $request, ['rules' => ['regex:/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,119}$/']]],
            'ai_base_url' => ['ai', 'studio.ai.base_url', 'url', $request],
            'ai_api_key' => ['ai', 'studio.ai.api_key', 'secret', $request],
            'ai_max_tokens' => ['ai', 'studio.ai.max_tokens', 'int', $request, ['min' => 64, 'max' => 8192]],
            'ai_daily_quota' => ['ai', 'studio.ai.daily_quota', 'int', $request, ['min' => 0, 'max' => 10000]],
        ];

        $registry = [];
        foreach ($items as $key => $item) {
            [$group, $config, $type, $effect] = $item;
            $extra = $item[4] ?? [];
            $registry[$key] = [
                'group' => $group,
                'config' => $config,
                'type' => $type,
                'effect' => $effect,
                'label' => 'studio_configuration.fields.'.$key,
                'nullable' => $type === 'bool' ? false : ($type === 'int' ? in_array($key, ['sms_gateway_sim'], true) : true),
                'min' => null,
                'max' => null,
                'values' => [],
                'rules' => [],
            ];
            $registry[$key] = array_replace($registry[$key], $extra);
        }

        return self::$registry = $registry;
    }

    /**
     * Keys of the secrets.
     *
     * @return list<string>
     */
    public static function secretKeys(): array
    {
        return array_keys(array_filter(self::registry(), static fn (array $def): bool => $def['type'] === 'secret'));
    }

    /**
     * Validation rules of one key (the value of the `settings.<key>` field).
     *
     * @return list<mixed>
     */
    public static function rulesFor(string $key): array
    {
        $def = self::registry()[$key];
        $rules = ['sometimes', $def['nullable'] || $def['type'] === 'secret' ? 'nullable' : 'required'];

        $rules = array_merge($rules, match ($def['type']) {
            'bool' => ['boolean'],
            'int' => ['integer', 'min:'.($def['min'] ?? 0), 'max:'.($def['max'] ?? PHP_INT_MAX)],
            'time' => ['date_format:H:i'],
            'email' => ['email:rfc', 'max:255'],
            'url' => ['url:http,https', 'max:255'],
            'enum' => ['string', 'in:'.implode(',', (array) $def['values'])],
            'secret' => ['string', 'max:512'],
            default => ['string', 'max:255'],
        });

        return array_merge($rules, (array) $def['rules']);
    }

    /**
     * The stored rows (key => raw text), cached. Empty when the table does
     * not exist yet, the database or the cache is unreachable. A reserved
     * key is never an override in a hosted project, whatever its table holds.
     *
     * @return array<string, string|null>
     */
    public function overrides(): array
    {
        return array_diff_key(array_intersect_key($this->rows(), self::registry()), array_flip($this->reservedKeys()));
    }

    /**
     * The keys this project may not override: RESERVED in a hosted project
     * (registry mode, not the installation), none otherwise.
     *
     * @return list<string>
     */
    public function reservedKeys(): array
    {
        return $this->config->get('projects.reserved_settings') === true ? self::RESERVED : [];
    }

    /**
     * Every stored row, whatever its key (the registry's, and the `feature_*`
     * rows of PlatformFeatures), cached.
     *
     * @return array<string, string|null>
     */
    public function rows(): array
    {
        try {
            $cached = $this->cache->get(self::CACHE_KEY);

            if (is_array($cached)) {
                /** @var array<string, string|null> $cached */
                return $cached;
            }

            if (! Schema::hasTable(self::TABLE)) {
                return [];
            }

            /** @var array<string, string|null> $stored */
            $stored = PlatformSetting::query()->pluck('value', 'key')->all();
            $this->cache->put(self::CACHE_KEY, $stored, self::CACHE_TTL);

            return $stored;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Copies the stored overrides into the config; a key whose row is gone
     * gets the config value it had before. With $restartOnly, only the keys
     * read once at boot (routes) are applied: the early phase of a request.
     * Never throws.
     */
    public function apply(bool $restartOnly = false): void
    {
        try {
            $overrides = $this->overrides();
            $graphql = false;

            foreach (self::registry() as $key => $def) {
                if ($restartOnly && $def['effect'] !== self::EFFECT_RESTART) {
                    continue;
                }

                $config = (string) $def['config'];

                if (array_key_exists($key, $overrides) && $this->decode($key, $overrides[$key], $value)) {
                    if (! array_key_exists($key, $this->originals)) {
                        $this->originals[$key] = $this->config->get($config);
                    }
                    $this->config->set($config, $value);
                    $graphql = $graphql || $def['group'] === 'graphql';
                } elseif (array_key_exists($key, $this->originals)) {
                    $this->config->set($config, $this->originals[$key]);
                    unset($this->originals[$key]);
                    $graphql = $graphql || $def['group'] === 'graphql';
                }
            }

            if (! $restartOnly) {
                app(PlatformFeatures::class)->apply($this->rows());
            }

            if ($graphql) {
                $this->syncLighthouse();
            }
        } catch (Throwable) {
            // The defaults stay.
        } finally {
            // Whatever was read or not: a brick the platform forbids the project stays cut.
            if (! $restartOnly) {
                PlatformFeatures::cutForbidden($this->config);
            }
        }
    }

    /**
     * The value a setting has without any override: what the config files
     * (the .env) give. Never meant for a secret's display.
     */
    public function default(string $key): mixed
    {
        $def = self::registry()[$key];

        return $this->normalize($def, array_key_exists($key, $this->originals)
            ? $this->originals[$key]
            : $this->config->get((string) $def['config']));
    }

    /**
     * The effective value (config after apply()).
     */
    public function effective(string $key): mixed
    {
        $def = self::registry()[$key];

        return $this->normalize($def, $this->config->get((string) $def['config']));
    }

    /**
     * Stores values, clears secrets and resets keys in one transaction, then
     * forgets the cache and applies the result to this request. A secret
     * submitted empty is kept; a reset key wins over a value sent for it.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $reset
     * @param  list<string>  $clear
     * @return array{changed: list<string>, reset: list<string>, cleared: list<string>}
     */
    public function update(array $values, array $reset = [], array $clear = [], ?int $updatedBy = null): array
    {
        $registry = array_diff_key(self::registry(), array_flip($this->reservedKeys()));
        $reset = array_values(array_intersect($reset, array_keys($registry)));
        $clear = array_values(array_diff(array_intersect($clear, self::secretKeys(), array_keys($registry)), $reset));
        $values = array_diff_key(array_intersect_key($values, $registry), array_flip($reset), array_flip($clear));

        $changed = [];
        $rows = [];
        foreach ($values as $key => $value) {
            $def = $registry[$key];

            if ($def['type'] === 'secret') {
                if ($value === null || $value === '') {
                    continue;
                }
                $vaultName = self::vaultName($key);
                $this->vault()->put($vaultName, (string) $value, 'Platform setting '.$key, $updatedBy, 'platform_settings');
                $rows[$key] = Vault::reference($vaultName);
            } else {
                $rows[$key] = (string) json_encode($this->normalize($def, $value));
            }
            $changed[] = $key;
        }
        foreach ($clear as $key) {
            $rows[$key] = '';
        }

        $dropped = array_merge($reset, $clear);

        PlatformSetting::query()->getConnection()->transaction(function () use ($rows, $reset, $updatedBy): void {
            if ($reset !== []) {
                PlatformSetting::query()->whereIn('key', $reset)->delete();
            }

            foreach ($rows as $key => $raw) {
                PlatformSetting::query()->updateOrCreate(['key' => $key], ['value' => $raw, 'updated_by' => $updatedBy]);
            }
        });

        foreach ($dropped as $key) {
            if ($registry[$key]['type'] === 'secret') {
                $this->vault()->forget(self::vaultName($key), 'platform_settings');
            }
        }

        $this->flush();
        $this->apply();

        return ['changed' => $changed, 'reset' => $reset, 'cleared' => $clear];
    }

    /**
     * A new Prometheus token, stored encrypted. It is returned here and
     * nowhere else: the caller shows it once.
     */
    public function rotateMetricsToken(?int $updatedBy = null): string
    {
        $token = Str::random(48);

        $this->update([self::METRICS_TOKEN => $token], [], [], $updatedBy);

        return $token;
    }

    /**
     * Name of the vault entry that holds a secret setting.
     */
    public static function vaultName(string $key): string
    {
        return 'platform.'.$key;
    }

    private function vault(): Vault
    {
        return app(Vault::class);
    }

    /**
     * Values the overrides replaced, so a project context can put them back
     * when it is left (ProjectContext).
     *
     * @return array<string, mixed>
     */
    public function originals(): array
    {
        return $this->originals;
    }

    /**
     * @param  array<string, mixed>  $originals
     */
    public function restoreOriginals(array $originals): void
    {
        $this->originals = $originals;
    }

    public function flush(): void
    {
        try {
            $this->cache->forget(self::CACHE_KEY);
        } catch (Throwable) {
            // Expires on its own.
        }
    }

    /**
     * The screen: groups in order, each with its items (value, default,
     * source, type, limits, effect, label key). A secret has neither value
     * nor default, only `configured`. `locked`: reserved to the installation,
     * not editable in this project.
     *
     * @return list<array{group: string, items: list<array<string, mixed>>}>
     */
    public function describe(): array
    {
        $overrides = $this->overrides();
        $reserved = $this->reservedKeys();
        $groups = array_fill_keys(self::GROUPS, []);

        foreach (self::registry() as $key => $def) {
            $secret = $def['type'] === 'secret';
            $stored = array_key_exists($key, $overrides) && $this->decode($key, $overrides[$key], $unused);

            $item = [
                'key' => $key,
                'type' => $def['type'],
                'label' => $def['label'],
                'effect' => $def['effect'],
                'source' => $stored ? 'studio' : 'default',
                'locked' => in_array($key, $reserved, true),
                'nullable' => $def['nullable'],
                'min' => $def['min'],
                'max' => $def['max'],
                'values' => $def['values'],
            ];

            if ($secret) {
                $item['configured'] = $this->isSet($this->config->get((string) $def['config']));
                $item['default_configured'] = $this->isSet(array_key_exists($key, $this->originals) ? $this->originals[$key] : $this->config->get((string) $def['config']));
            } else {
                $item['value'] = $this->effective($key);
                $item['default'] = $this->default($key);
            }

            $groups[(string) $def['group']][] = $item;
        }

        return array_map(static fn (string $group, array $items): array => ['group' => $group, 'items' => $items], array_keys($groups), array_values($groups));
    }

    /**
     * What stays in the environment, with the current effective value:
     * booleans and non-secret values shown, keys and passwords only as
     * configured or not. Never a secret value.
     *
     * @return list<array{id: string, reason: string, how: string, items: list<array<string, mixed>>}>
     */
    public function envOnly(): array
    {
        $default = (string) $this->config->get('database.default', 'pgsql');
        $connection = (array) $this->config->get('database.connections.'.$default, []);

        $value = static fn (string $env, mixed $current): array => ['env' => $env, 'kind' => 'value', 'value' => is_scalar($current) && $current !== '' ? (string) $current : null, 'configured' => null];
        $secret = static fn (string $env, mixed $current): array => ['env' => $env, 'kind' => 'secret', 'value' => null, 'configured' => is_string($current) && $current !== ''];
        $flag = fn (string $env, string $config): array => ['env' => $env, 'kind' => 'boolean', 'value' => (bool) $this->config->get($config), 'configured' => null];

        $readHost = $this->config->get('database.connections.pgsql_read.host');
        $readPort = $this->config->get('database.connections.pgsql_read.port');
        $hasReadHost = $this->isSet($readHost)
            && ($readHost !== ($connection['host'] ?? null) || $readPort !== ($connection['port'] ?? null));

        return [
            [
                'id' => 'database',
                'reason' => 'studio_configuration.env.database_reason',
                'how' => 'studio_configuration.env.database_how',
                'items' => [
                    $value('DB_HOST', $connection['host'] ?? null),
                    $value('DB_PORT', $connection['port'] ?? null),
                    $value('DB_SSLMODE', $connection['sslmode'] ?? null),
                    $value('DB_READ_HOST', $hasReadHost ? $readHost : null),
                    $value('DB_READ_PORT', $hasReadHost ? $readPort : null),
                    $value('REST_READ_CONNECTION', $this->config->get('rest.read_connection')),
                ],
            ],
            [
                'id' => 'keys',
                'reason' => 'studio_configuration.env.keys_reason',
                'how' => 'studio_configuration.env.keys_how',
                'items' => [
                    $secret('APP_KEY', $this->config->get('app.key')),
                    $secret('BACKUP_SETTINGS_KEY', $this->config->get('studio.database.backup_settings_key')),
                ],
            ],
            [
                'id' => 'safety',
                'reason' => 'studio_configuration.env.safety_reason',
                'how' => 'studio_configuration.env.safety_how',
                'items' => [
                    $flag('STUDIO_SQL_WRITES', 'studio.sql.allow_writes'),
                    $flag('STUDIO_POLICY_WRITES', 'studio.policies.allow_writes'),
                    $flag('STUDIO_SCHEMA_WRITES', 'studio.schema.allow_writes'),
                    $flag('STUDIO_DATABASE_RESTORE', 'studio.database.restore_enabled'),
                    $flag('STUDIO_CONNECTIONS_ALLOW_SUPERUSER_KILL', 'studio.connections.allow_superuser_kill'),
                ],
            ],
        ];
    }

    /**
     * Lighthouse reads its own keys, which the GraphQL package derives from
     * graphql.* at boot: derive them again.
     */
    private function syncLighthouse(): void
    {
        if (! $this->config->has('lighthouse.security')) {
            return;
        }

        $this->config->set('lighthouse.security.max_query_depth', max(0, (int) $this->config->get('graphql.max_depth')));
        $this->config->set('lighthouse.security.max_query_complexity', max(0, (int) $this->config->get('graphql.max_complexity')));
        $this->config->set('lighthouse.security.disable_introspection', $this->config->get('graphql.introspection')
            ? DisableIntrospection::DISABLED
            : DisableIntrospection::ENABLED);
    }

    /**
     * Decodes a stored row. False when it cannot be read (a secret that the
     * current APP_KEY cannot decrypt): the default then stays.
     */
    private function decode(string $key, ?string $raw, mixed &$value): bool
    {
        $def = self::registry()[$key];

        if ($def['type'] === 'secret') {
            if ($raw === null || $raw === '') {
                $value = null;

                return true;
            }

            try {
                if (Vault::isReference($raw)) {
                    $found = $this->vault()->get(Vault::nameFromReference($raw), 'platform_settings');
                    if ($found === null) {
                        return false;
                    }
                    $value = $found;

                    return true;
                }

                $value = Crypt::decryptString($raw);

                return true;
            } catch (Throwable) {
                return false;
            }
        }

        $value = $this->normalize($def, json_decode((string) $raw, true));

        return true;
    }

    /**
     * @param  array<string, mixed>  $def
     */
    private function normalize(array $def, mixed $value): mixed
    {
        return match ($def['type']) {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'int' => is_numeric($value) ? (int) $value : ($def['nullable'] ? null : 0),
            'secret' => $this->isSet($value) ? (string) $value : null,
            default => is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null,
        };
    }

    private function isSet(mixed $value): bool
    {
        return is_scalar($value) && trim((string) $value) !== '';
    }
}
