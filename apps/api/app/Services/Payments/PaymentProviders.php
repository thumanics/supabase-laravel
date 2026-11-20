<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Services\Payments\Gateways\MtnMomoGateway;
use App\Services\Payments\Gateways\OrangeMoneyGateway;
use App\Services\Payments\Gateways\WaveGateway;
use Illuminate\Contracts\Container\Container;

/**
 * The providers: which exist, which are enabled (setting), which are usable
 * (enabled and credentials present), their mode and their amount limits.
 */
class PaymentProviders
{
    public const WAVE = 'wave';

    public const ORANGE_MONEY = 'orange_money';

    public const MTN_MOMO = 'mtn_momo';

    /** @var list<string> */
    public const ALL = [self::WAVE, self::ORANGE_MONEY, self::MTN_MOMO];

    public function __construct(private readonly Container $app) {}

    public static function exists(string $provider): bool
    {
        return in_array($provider, self::ALL, true);
    }

    public function gateway(string $provider): PaymentGateway
    {
        return match ($provider) {
            self::WAVE => $this->app->make(WaveGateway::class),
            self::ORANGE_MONEY => $this->app->make(OrangeMoneyGateway::class),
            self::MTN_MOMO => $this->app->make(MtnMomoGateway::class),
            default => throw new \InvalidArgumentException('Unknown payment provider.'),
        };
    }

    /**
     * @return list<string>
     */
    public function enabled(): array
    {
        $listed = array_map('trim', explode(',', (string) config('payments.enabled_providers', '')));

        return array_values(array_intersect(self::ALL, $listed));
    }

    public function isEnabled(string $provider): bool
    {
        return in_array($provider, $this->enabled(), true);
    }

    public function usable(string $provider): bool
    {
        return self::exists($provider) && $this->isEnabled($provider) && $this->gateway($provider)->configured();
    }

    public function mode(string $provider): string
    {
        return config("payments.{$provider}.mode") === 'production' ? 'production' : 'test';
    }

    /**
     * Limits in minor units of the currency; max 0 means none.
     *
     * @return array{min: int, max: int}
     */
    public function limits(string $provider, string $currency): array
    {
        return [
            'min' => PaymentMoney::fromMajor(max(0, (int) config("payments.{$provider}.min_amount", 0)), $currency),
            'max' => PaymentMoney::fromMajor(max(0, (int) config("payments.{$provider}.max_amount", 0)), $currency),
        ];
    }
}
