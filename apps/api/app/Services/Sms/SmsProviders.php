<?php

declare(strict_types=1);

namespace App\Services\Sms;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use SupabaseLaravel\Auth\Contracts\SmsSender;
use SupabaseLaravel\Auth\Services\Sms\AndroidGatewaySmsSender;
use SupabaseLaravel\Auth\Services\Sms\LogSmsSender;
use SupabaseLaravel\Auth\Services\Sms\TwilioSmsSender;

/**
 * The providers a message may leave through, in the order they are tried:
 * studio.sms.providers (a comma list set in Studio > Configuration) or, when
 * it is empty, the driver of supabase-auth.sms. A name is `android_gateway`,
 * `twilio`, `log` or the class of another SmsSender.
 */
class SmsProviders
{
    public const ANDROID_GATEWAY = 'android_gateway';

    public const TWILIO = 'twilio';

    public const LOG = 'log';

    public function __construct(
        private readonly Container $container,
        private readonly Config $config,
    ) {}

    /**
     * @return list<string>
     */
    public function order(): array
    {
        $configured = array_values(array_unique(array_filter(array_map(
            static fn (string $name): string => trim($name),
            explode(',', (string) $this->config->get('studio.sms.providers', '')),
        ))));

        return $configured !== [] ? $configured : [(string) $this->config->get('supabase-auth.sms.driver', self::LOG)];
    }

    public function make(string $name): SmsSender
    {
        $sender = match ($name) {
            self::ANDROID_GATEWAY => $this->container->make(AndroidGatewaySmsSender::class),
            self::TWILIO => $this->container->make(TwilioSmsSender::class),
            self::LOG => $this->container->make(LogSmsSender::class),
            default => class_exists($name) ? $this->container->make($name) : null,
        };

        if (! $sender instanceof SmsSender) {
            throw new InvalidArgumentException("Unknown SMS provider [{$name}].");
        }

        return $sender;
    }

    /**
     * Whether the credentials of a provider are all there (nothing is called).
     */
    public function configured(string $name): bool
    {
        return match ($name) {
            self::ANDROID_GATEWAY => $this->filled('supabase-auth.sms.android_gateway.url')
                && $this->filled('supabase-auth.sms.android_gateway.username')
                && $this->filled('supabase-auth.sms.android_gateway.password'),
            self::TWILIO => $this->filled('supabase-auth.sms.twilio.account_sid')
                && $this->filled('supabase-auth.sms.twilio.auth_token')
                && ($this->filled('supabase-auth.sms.twilio.from') || $this->filled('supabase-auth.sms.twilio.messaging_service_sid')),
            default => true,
        };
    }

    private function filled(string $key): bool
    {
        return trim((string) $this->config->get($key, '')) !== '';
    }
}
