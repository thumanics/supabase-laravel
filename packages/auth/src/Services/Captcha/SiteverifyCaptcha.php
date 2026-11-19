<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Captcha;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\RequestException;
use SupabaseLaravel\Auth\Contracts\CaptchaVerifier;
use SupabaseLaravel\Auth\Exceptions\CaptchaUnavailable;

/**
 * Turnstile (Cloudflare) and hCaptcha: the token is sent with the secret
 * (CAPTCHA_SECRET) to the provider's siteverify endpoint. An answer that is
 * not a clean yes or no (outage, timeout, server error, refused secret)
 * raises CaptchaUnavailable.
 */
final class SiteverifyCaptcha implements CaptchaVerifier
{
    public const ENDPOINTS = [
        'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'hcaptcha' => 'https://api.hcaptcha.com/siteverify',
    ];

    /** Answers that mean the server is misconfigured, not that the person failed. */
    private const CONFIGURATION_ERRORS = ['missing-input-secret', 'invalid-input-secret', 'invalid-or-already-seen-sitekey', 'sitekey-secret-mismatch'];

    public function __construct(
        private readonly string $provider,
        private readonly Config $config,
        private readonly Http $http,
    ) {}

    public function verify(string $token, ?string $ip = null): bool
    {
        $secret = (string) $this->config->get('supabase-auth.captcha.secret', '');
        if ($secret === '') {
            throw new CaptchaUnavailable('CAPTCHA_SECRET is not set.');
        }

        $fields = array_filter([
            'secret' => $secret,
            'response' => $token,
            'remoteip' => $ip,
            'sitekey' => $this->provider === 'hcaptcha' ? (string) $this->config->get('supabase-auth.captcha.site_key', '') : null,
        ], static fn (?string $value): bool => $value !== null && $value !== '');

        try {
            $response = $this->http
                ->asForm()
                ->timeout(max(1, (int) $this->config->get('supabase-auth.captcha.timeout', 5)))
                ->post(self::ENDPOINTS[$this->provider], $fields)
                ->throw();
        } catch (ConnectionException|RequestException $e) {
            throw new CaptchaUnavailable("The {$this->provider} verification failed: ".$e->getMessage(), 0, $e);
        }

        $body = $response->json();
        if (! is_array($body) || ! is_bool($body['success'] ?? null)) {
            throw new CaptchaUnavailable("The {$this->provider} verification answered nothing readable.");
        }

        if ($body['success']) {
            return true;
        }

        $errors = array_map('strval', (array) ($body['error-codes'] ?? []));
        if (array_intersect($errors, self::CONFIGURATION_ERRORS) !== []) {
            throw new CaptchaUnavailable("The {$this->provider} verification refused the configuration: ".implode(', ', $errors));
        }

        return false;
    }
}
