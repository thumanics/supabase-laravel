<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Captcha;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Factory as Http;
use SupabaseLaravel\Auth\Contracts\CaptchaVerifier;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * The CAPTCHA the platform currently asks for: whether it is on and which
 * provider verifies it (both editable from the studio, see AuthSettings),
 * what the guest pages need to render it, and the verifier itself.
 */
final class CaptchaManager
{
    public const PROVIDERS = ['pow', 'turnstile', 'hcaptcha'];

    public function __construct(
        private readonly AuthSettings $settings,
        private readonly Config $config,
        private readonly Container $container,
        private readonly Http $http,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get(AuthSettings::CAPTCHA_ENABLED);
    }

    public function provider(): string
    {
        return self::normalizeProvider($this->settings->get(AuthSettings::CAPTCHA_PROVIDER));
    }

    public static function normalizeProvider(mixed $provider): string
    {
        $provider = is_string($provider) ? strtolower(trim($provider)) : '';

        return in_array($provider, self::PROVIDERS, true) ? $provider : 'pow';
    }

    /** Providers that verify through a third party and need keys. */
    public static function needsKeys(string $provider): bool
    {
        return $provider !== 'pow';
    }

    public function siteKey(): ?string
    {
        $key = trim((string) $this->config->get('supabase-auth.captcha.site_key', ''));

        return $key === '' ? null : $key;
    }

    public function secretConfigured(): bool
    {
        return trim((string) $this->config->get('supabase-auth.captcha.secret', '')) !== '';
    }

    /** True when the provider has what it needs (always for `pow`). */
    public function configured(string $provider): bool
    {
        return ! self::needsKeys($provider) || ($this->siteKey() !== null && $this->secretConfigured());
    }

    public function failOpen(): bool
    {
        return (bool) $this->config->get('supabase-auth.captcha.fail_open', false);
    }

    /**
     * What a guest page may know: never the secret, and the site key only
     * for the providers that use one.
     *
     * @return array{enabled: bool, provider: string, site_key: string|null}
     */
    public function publicConfig(): array
    {
        $provider = $this->provider();

        return [
            'enabled' => $this->enabled(),
            'provider' => $provider,
            'site_key' => self::needsKeys($provider) ? $this->siteKey() : null,
        ];
    }

    public function pow(): PowCaptcha
    {
        return $this->container->make(PowCaptcha::class);
    }

    public function verifier(?string $provider = null): CaptchaVerifier
    {
        $provider ??= $this->provider();

        return match ($provider) {
            'turnstile', 'hcaptcha' => new SiteverifyCaptcha($provider, $this->config, $this->http),
            default => $this->pow(),
        };
    }
}
