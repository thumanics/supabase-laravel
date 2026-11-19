<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\SmsMessage;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The state of each SMS provider: configured, reachable (the Android
 * gateway is asked, Twilio is never called just to look), the phone last seen
 * and whether it is online (when the private server lists its devices), last
 * success and failure, and the counts and failure rate of the last 24 hours
 * from the log. Cached for studio.sms.health_ttl seconds (60): the screen and
 * the alerts share one reading. Never throws, never holds a secret or a
 * number.
 *
 * @phpstan-type Provider array{name: string, configured: bool, position: int|null, reachable: bool|null, authorized: bool|null, gateway_status: string|null, device_last_seen: string|null, device_online: bool|null, last_success_at: string|null, last_failure_at: string|null, last_error: string|null, sent_24h: int, delivered_24h: int, failed_24h: int, failure_rate_24h: float|null}
 */
class SmsHealth
{
    public const CACHE_KEY = 'studio.sms.health';

    public function __construct(
        private readonly SmsProviders $providers,
        private readonly AndroidGatewayApi $gateway,
        private readonly Config $config,
    ) {}

    /**
     * @return array{checked_at: string, providers: list<Provider>, totals: array{sent: int, delivered: int, failed: int, queued: int}}
     */
    public function report(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        /** @var array{checked_at: string, providers: list<Provider>, totals: array{sent: int, delivered: int, failed: int, queued: int}} */
        return Cache::remember(self::CACHE_KEY, max(1, (int) $this->config->get('studio.sms.health_ttl', 60)), fn (): array => $this->build());
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Minutes the Android gateway has been out of reach (the phone not seen
     * or the server not answering); 0 while it is fine; null when it does
     * not apply (not configured) or cannot be told.
     */
    public function gatewayOfflineMinutes(): ?float
    {
        $gateway = collect($this->report()['providers'])->firstWhere('name', SmsProviders::ANDROID_GATEWAY);

        if ($gateway === null || ! $gateway['configured']) {
            return null;
        }

        $since = null;

        if ($gateway['device_last_seen'] !== null) {
            $since = Carbon::parse($gateway['device_last_seen']);
        } elseif ($gateway['reachable'] === false) {
            $since = $gateway['last_success_at'] === null ? null : Carbon::parse($gateway['last_success_at']);
        } elseif ($gateway['reachable'] === true) {
            return 0.0;
        }

        if ($since === null) {
            return null;
        }

        $offline = $gateway['device_online'] === true ? 0.0 : max(0.0, $since->diffInSeconds(now(), false) / 60);

        return round($offline, 2);
    }

    /**
     * @return array{checked_at: string, providers: list<Provider>, totals: array{sent: int, delivered: int, failed: int, queued: int}}
     */
    private function build(): array
    {
        $order = $this->providers->order();
        $names = array_values(array_unique(array_merge($order, [SmsProviders::ANDROID_GATEWAY, SmsProviders::TWILIO])));
        $stats = $this->stats();
        $providers = [];

        foreach ($names as $name) {
            $position = array_search($name, $order, true);
            $own = $stats['providers'][$name] ?? ['sent' => 0, 'delivered' => 0, 'failed' => 0, 'last_success_at' => null, 'last_failure_at' => null, 'last_error' => null];
            $judged = $own['sent'] + $own['delivered'] + $own['failed'];

            $providers[] = [
                'name' => $name,
                'configured' => $this->providers->configured($name),
                'position' => $position === false ? null : $position + 1,
                'reachable' => null,
                'authorized' => null,
                'gateway_status' => null,
                'device_last_seen' => null,
                'device_online' => null,
                'last_success_at' => $own['last_success_at'],
                'last_failure_at' => $own['last_failure_at'],
                'last_error' => $own['last_error'],
                'sent_24h' => $own['sent'],
                'delivered_24h' => $own['delivered'],
                'failed_24h' => $own['failed'],
                'failure_rate_24h' => $judged === 0 ? null : round($own['failed'] * 100 / $judged, 1),
            ];
        }

        foreach ($providers as $index => $provider) {
            if ($provider['name'] === SmsProviders::ANDROID_GATEWAY && $provider['configured']) {
                $providers[$index] = $this->probeGateway($provider);
            }
        }

        return ['checked_at' => now()->toIso8601String(), 'providers' => $providers, 'totals' => $stats['totals']];
    }

    /**
     * @param  Provider  $provider
     * @return Provider
     */
    private function probeGateway(array $provider): array
    {
        try {
            $health = $this->gateway->health();
            $provider['reachable'] = $health['reachable'];
            $provider['authorized'] = $health['reachable'] ? $health['authorized'] : null;
            $provider['gateway_status'] = $health['status'];

            if ($health['reachable'] && $health['authorized']) {
                $devices = $this->gateway->devices();
                $seen = collect($devices ?? [])->pluck('last_seen')->filter()->map(fn (string $at): Carbon => Carbon::parse($at))->sortDesc()->first();

                if ($seen instanceof Carbon) {
                    $provider['device_last_seen'] = $seen->toIso8601String();
                    $provider['device_online'] = $seen->greaterThanOrEqualTo(now()->subMinutes(max(1, (int) $this->config->get('studio.sms.device_offline_minutes', 10))));
                }
            }
        } catch (Throwable) {
            $provider['reachable'] = false;
        }

        return $provider;
    }

    /**
     * @return array{providers: array<string, array{sent: int, delivered: int, failed: int, last_success_at: string|null, last_failure_at: string|null, last_error: string|null}>, totals: array{sent: int, delivered: int, failed: int, queued: int}}
     */
    private function stats(): array
    {
        $totals = ['sent' => 0, 'delivered' => 0, 'failed' => 0, 'queued' => 0];
        $providers = [];

        try {
            $rows = SmsMessage::query()->since(now()->subDay())
                ->selectRaw('provider, status, count(*) as total')
                ->groupBy('provider', 'status')
                ->get();

            foreach ($rows as $row) {
                $status = (string) $row->status;
                $providers[$row->provider][$status] = (int) $row->getAttribute('total');
                $totals[$status] = ($totals[$status] ?? 0) + (int) $row->getAttribute('total');
            }

            foreach (SmsMessage::query()->selectRaw('provider, max(sent_at) as ok, max(failed_at) as ko')->groupBy('provider')->get() as $row) {
                $providers[$row->provider]['last_success_at'] = $row->getAttribute('ok') === null ? null : Carbon::parse((string) $row->getAttribute('ok'))->toIso8601String();
                $providers[$row->provider]['last_failure_at'] = $row->getAttribute('ko') === null ? null : Carbon::parse((string) $row->getAttribute('ko'))->toIso8601String();
            }

            foreach (array_keys($providers) as $name) {
                $providers[$name]['last_error'] = SmsMessage::query()->where('provider', $name)->where('status', SmsMessage::FAILED)->whereNotNull('error')->latest('failed_at')->value('error');
            }
        } catch (Throwable) {
            // The table is not migrated yet: nothing to report.
        }

        foreach ($providers as $name => $own) {
            $providers[$name] = [
                'sent' => (int) ($own[SmsMessage::SENT] ?? 0),
                'delivered' => (int) ($own[SmsMessage::DELIVERED] ?? 0),
                'failed' => (int) ($own[SmsMessage::FAILED] ?? 0),
                'last_success_at' => $own['last_success_at'] ?? null,
                'last_failure_at' => $own['last_failure_at'] ?? null,
                'last_error' => $own['last_error'] ?? null,
            ];
        }

        return ['providers' => $providers, 'totals' => $totals];
    }
}
