<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Settings;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use SupabaseLaravel\Auth\Models\AuthSetting;
use SupabaseLaravel\Auth\Services\Captcha\CaptchaManager;
use SupabaseLaravel\Auth\Services\PasskeyService;

/**
 * The auth settings of the platform, what the Supabase dashboard exposes
 * under Authentication > Configuration > General
 * (https://supabase.com/docs/guides/auth/general-configuration): allow new
 * users to sign up, minimum password length, session and token lifetimes,
 * enabled external providers; plus "MFA required for administrators", an
 * addition of ours.
 *
 * Each key has a default taken from config/supabase-auth.php; a value
 * stored in auth_settings overrides it. The stored values are cached and,
 * on every request of the `api` group, copied into the config keys the
 * rest of the package reads (ApplyAuthSettings middleware), so a change is
 * honoured by the next request without a deployment.
 */
final class AuthSettings
{
    public const SIGNUP_ENABLED = 'signup_enabled';

    public const PASSWORD_MIN_LENGTH = 'password_min_length';

    public const MFA_REQUIRED_FOR_ADMINS = 'mfa_required_for_admins';

    public const SESSION_IDLE_MINUTES = 'session_idle_minutes';

    public const SESSION_MAX_MINUTES = 'session_max_minutes';

    public const JWT_TTL_SECONDS = 'jwt_ttl_seconds';

    public const REFRESH_TTL_MINUTES = 'refresh_ttl_minutes';

    public const EXTERNAL_PROVIDERS = 'external_providers';

    public const PASSKEYS_ENABLED = 'passkeys_enabled';

    public const SMS_ENABLED = 'sms_enabled';

    public const SSO_ENABLED = 'sso_enabled';

    public const CAPTCHA_ENABLED = 'captcha_enabled';

    public const CAPTCHA_PROVIDER = 'captcha_provider';

    public const ANONYMOUS_SIGN_INS = 'enable_anonymous_sign_ins';

    /**
     * Setting key => config key holding its default (and receiving the
     * effective value through apply()).
     *
     * @var array<string, string>
     */
    public const CONFIG_KEYS = [
        self::SIGNUP_ENABLED => 'supabase-auth.settings.signup_enabled',
        self::PASSWORD_MIN_LENGTH => 'supabase-auth.settings.password_min_length',
        self::MFA_REQUIRED_FOR_ADMINS => 'supabase-auth.settings.mfa_required_for_admins',
        self::SESSION_IDLE_MINUTES => 'supabase-auth.sessions.idle_timeout_minutes',
        self::SESSION_MAX_MINUTES => 'supabase-auth.sessions.max_lifetime_minutes',
        self::JWT_TTL_SECONDS => 'supabase-auth.jwt.ttl_seconds',
        self::REFRESH_TTL_MINUTES => 'supabase-auth.refresh.ttl_minutes',
        self::EXTERNAL_PROVIDERS => 'supabase-auth.external.providers',
        self::PASSKEYS_ENABLED => 'supabase-auth.webauthn.enabled',
        self::SMS_ENABLED => 'supabase-auth.sms.enabled',
        self::SSO_ENABLED => 'supabase-auth.sso.enabled',
        self::CAPTCHA_ENABLED => 'supabase-auth.captcha.enabled',
        self::CAPTCHA_PROVIDER => 'supabase-auth.captcha.provider',
        self::ANONYMOUS_SIGN_INS => 'supabase-auth.settings.enable_anonymous_sign_ins',
    ];

    /** @var array<string, mixed> the config values before any override */
    private array $defaults = [];

    public function __construct(
        private readonly Config $config,
        private readonly Cache $cache,
        private readonly ConnectionResolverInterface $db,
    ) {
        foreach (self::CONFIG_KEYS as $key => $configKey) {
            $this->defaults[$key] = $this->normalize($key, $this->config->get($configKey));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return $this->defaults;
    }

    /**
     * The effective values: the stored rows, else the current config (a key
     * without a row is never written back, so an application or a test that
     * changes the config at runtime keeps being honoured).
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $stored = $this->overrides();

        $values = [];
        foreach (self::CONFIG_KEYS as $key => $configKey) {
            $values[$key] = $this->normalize($key, array_key_exists($key, $stored) ? $stored[$key] : $this->config->get($configKey));
        }

        return $values;
    }

    /**
     * The keys stored in auth_settings (cached).
     *
     * @return array<string, mixed>
     */
    public function overrides(): array
    {
        /** @var array<string, mixed> $stored */
        $stored = $this->cache->remember($this->cacheKey(), $this->ttl(), fn (): array => $this->stored());

        return array_intersect_key($stored, self::CONFIG_KEYS);
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    public function signupEnabled(): bool
    {
        return (bool) $this->get(self::SIGNUP_ENABLED);
    }

    /**
     * Whether POST /auth/v1/signup without an e-mail or a phone creates an
     * anonymous user (Supabase "Allow anonymous sign-ins").
     */
    public function anonymousSignInsEnabled(): bool
    {
        return (bool) $this->get(self::ANONYMOUS_SIGN_INS);
    }

    /**
     * The sign-in methods a guest page may offer besides the password:
     * switched on, and usable (the passkeys need their library).
     *
     * @return array{passkey: bool, sms: bool, sso: bool}
     */
    public function signInMethods(): array
    {
        return [
            'passkey' => (bool) $this->get(self::PASSKEYS_ENABLED) && PasskeyService::available(),
            'sms' => (bool) $this->get(self::SMS_ENABLED),
            'sso' => (bool) $this->get(self::SSO_ENABLED),
        ];
    }

    public function passwordMinLength(): int
    {
        return (int) $this->get(self::PASSWORD_MIN_LENGTH);
    }

    public function mfaRequiredForAdmins(): bool
    {
        return (bool) $this->get(self::MFA_REQUIRED_FOR_ADMINS);
    }

    /**
     * True when the setting is on and the account holds one of the
     * administrator roles (`supabase-auth.admin_roles`).
     */
    public function mfaRequiredFor(?Authenticatable $user): bool
    {
        return $user !== null && $this->mfaRequiredForAdmins() && $this->isAdmin($user);
    }

    public function isAdmin(Authenticatable $user): bool
    {
        $roles = (array) $this->config->get('supabase-auth.admin_roles', ['admin']);

        return $roles !== [] && method_exists($user, 'hasAnyRole') && (bool) $user->hasAnyRole($roles);
    }

    /**
     * Stores the given keys (the others are untouched) and deletes the rows
     * of the keys to reset, in one transaction, then forgets the cache and
     * applies the new values to this request. A reset key gets the value of
     * the config (.env) back; it wins over a value sent for the same key.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $reset
     * @return array<string, mixed> the effective values after the write
     */
    public function update(array $values, ?int $updatedBy = null, array $reset = []): array
    {
        $reset = array_values(array_intersect($reset, array_keys(self::CONFIG_KEYS)));
        $values = array_diff_key($values, array_flip($reset));

        $this->db->connection()->transaction(function () use ($values, $updatedBy, $reset): void {
            if ($reset !== []) {
                AuthSetting::query()->whereIn('key', $reset)->delete();
            }

            foreach ($values as $key => $value) {
                if (! array_key_exists($key, self::CONFIG_KEYS)) {
                    continue;
                }

                AuthSetting::query()->updateOrCreate(
                    ['key' => $key],
                    ['value' => $this->normalize($key, $value), 'updated_by' => $updatedBy],
                );
            }
        });

        // The override of a reset key was copied into the config earlier in
        // this request (apply()): give the config its own value back.
        foreach ($reset as $key) {
            $this->config->set(self::CONFIG_KEYS[$key], $this->defaults[$key]);
        }

        $this->flush();
        $this->apply();

        return $this->all();
    }

    public function flush(): void
    {
        $this->cache->forget($this->cacheKey());
    }

    /**
     * Copies the stored overrides into the config keys the package reads
     * (session lifetimes, token TTLs, providers...).
     */
    public function apply(): void
    {
        foreach ($this->overrides() as $key => $value) {
            $this->config->set(self::CONFIG_KEYS[$key], $this->normalize($key, $value));
        }
    }

    /**
     * External providers that can be enabled: those with credentials in
     * config/services.php (`services.{provider}.client_id`).
     *
     * @return list<string>
     */
    public function availableProviders(): array
    {
        $providers = [];
        foreach ((array) $this->config->get('services', []) as $name => $service) {
            if (is_string($name) && is_array($service) && ($service['client_id'] ?? null) !== null) {
                $providers[] = strtolower($name);
            }
        }
        sort($providers);

        return $providers;
    }

    /**
     * Every external provider the administration lists: those of
     * `supabase-auth.external.supported`, plus any other provider with
     * credentials in config/services.php or currently enabled. For each one:
     * whether its credentials are set, whether it is enabled, and the names
     * of the environment variables config/services.php reads for it. Never a
     * client id or a secret.
     *
     * @return list<array{name: string, configured: bool, enabled: bool, env: list<string>}>
     */
    public function providers(): array
    {
        $configured = $this->availableProviders();
        /** @var list<string> $enabled */
        $enabled = (array) $this->get(self::EXTERNAL_PROVIDERS);
        /** @var list<string> $supported */
        $supported = $this->normalize(self::EXTERNAL_PROVIDERS, $this->config->get('supabase-auth.external.supported', []));

        $names = array_values(array_unique([...$supported, ...$configured, ...$enabled]));
        sort($names);

        return array_map(static function (string $name) use ($configured, $enabled): array {
            $prefix = strtoupper((string) preg_replace('/[^a-z0-9]+/i', '_', $name));
            $isConfigured = in_array($name, $configured, true);

            return [
                'name' => $name,
                'configured' => $isConfigured,
                // An enabled provider without credentials is refused by the routes.
                'enabled' => $isConfigured && in_array($name, $enabled, true),
                'env' => ["{$prefix}_CLIENT_ID", "{$prefix}_CLIENT_SECRET", "{$prefix}_REDIRECT_URI"],
            ];
        }, $names);
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        try {
            /** @var array<string, mixed> */
            return AuthSetting::query()->pluck('value', 'key')->all();
        } catch (QueryException) {
            // Table not migrated yet: the defaults apply.
            return [];
        }
    }

    private function normalize(string $key, mixed $value): mixed
    {
        return match ($key) {
            self::SIGNUP_ENABLED, self::MFA_REQUIRED_FOR_ADMINS,
            self::PASSKEYS_ENABLED, self::SMS_ENABLED, self::SSO_ENABLED, self::CAPTCHA_ENABLED,
            self::ANONYMOUS_SIGN_INS => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            self::CAPTCHA_PROVIDER => CaptchaManager::normalizeProvider($value),
            self::SESSION_MAX_MINUTES => $value === null || $value === '' ? null : (int) $value,
            self::EXTERNAL_PROVIDERS => array_values(array_filter(array_map(
                static fn (mixed $provider): string => strtolower(trim(is_scalar($provider) ? (string) $provider : '')),
                is_array($value) ? $value : [],
            ), static fn (string $provider): bool => $provider !== '')),
            default => is_numeric($value) ? (int) $value : 0,
        };
    }

    private function cacheKey(): string
    {
        return (string) $this->config->get('supabase-auth.settings.cache_key', 'supabase-auth.settings');
    }

    private function ttl(): int
    {
        return (int) $this->config->get('supabase-auth.settings.cache_ttl_seconds', 300);
    }
}
