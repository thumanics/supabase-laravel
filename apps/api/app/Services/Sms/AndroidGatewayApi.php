<?php

declare(strict_types=1);

namespace App\Services\Sms;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;
use SupabaseLaravel\Auth\Contracts\OutboundUrlGuard;
use Throwable;

/**
 * The management side of the "SMS Gateway for Android" API
 * (https://docs.sms-gate.app, OpenAPI at capcom6.github.io/android-sms-gateway):
 * health, devices, webhooks and the device settings. It lives beside the
 * address the messages are posted to (studio > configuration): with the path
 * `/api/3rdparty/v1/messages` of a private server the siblings are
 * `/api/3rdparty/v1/webhooks`, `/devices`, `/health` and `/settings`; with the
 * `/message` of the local server mode they are at the root of the phone.
 *
 * Every call is checked and pinned by the OutboundUrlGuard, never follows a
 * redirect (the credentials only go to the checked host), and throws a
 * RuntimeException whose message holds neither credentials nor address.
 */
class AndroidGatewayApi
{
    /** Events whose reports update the log. */
    public const EVENTS = ['sms:sent', 'sms:delivered', 'sms:failed'];

    public function __construct(
        private readonly HttpFactory $http,
        private readonly Config $config,
        private readonly OutboundUrlGuard $guard,
    ) {}

    public function configured(): bool
    {
        return $this->setting('url') !== '' && $this->setting('username') !== '' && $this->setting('password') !== '';
    }

    /**
     * The URL of a sibling resource of the messages endpoint.
     */
    public function endpoint(string $resource): string
    {
        $path = $this->setting('path') ?: '/message';
        $directory = preg_replace('#/messages?$#', '', '/'.trim($path, '/')) ?? '';

        return rtrim($this->setting('url'), '/').rtrim($directory, '/').'/'.$resource;
    }

    /**
     * Whether the gateway answers. A refusal of the credentials still means
     * it is reachable (`authorized` tells them apart).
     *
     * @return array{reachable: bool, authorized: bool, status: string|null}
     */
    public function health(): array
    {
        $this->assertConfigured();

        try {
            $response = $this->request()->get($this->endpoint('health'));

            // A private server also answers at its root.
            if ($response->status() === 404) {
                $response = $this->request()->get(rtrim($this->setting('url'), '/').'/health');
            }
        } catch (ConnectionException) {
            return ['reachable' => false, 'authorized' => false, 'status' => null];
        }

        $status = $response->json('status');

        return [
            'reachable' => $response->status() < 500,
            'authorized' => ! in_array($response->status(), [401, 403], true),
            'status' => is_string($status) && in_array($status, ['pass', 'warn', 'fail'], true) ? $status : null,
        ];
    }

    /**
     * The phones registered on the server (`lastSeen`); null when the
     * endpoint does not exist (local server mode: the phone is the server).
     *
     * @return list<array{id: string, name: string|null, last_seen: string|null}>|null
     */
    public function devices(): ?array
    {
        $this->assertConfigured();

        $response = $this->request()->get($this->endpoint('devices'));

        if (in_array($response->status(), [404, 405], true)) {
            return null;
        }

        $this->assertOk($response);

        $devices = [];
        foreach ((array) $response->json() as $device) {
            if (! is_array($device)) {
                continue;
            }

            $devices[] = [
                'id' => (string) ($device['id'] ?? ''),
                'name' => is_string($device['name'] ?? null) ? $device['name'] : null,
                'last_seen' => is_string($device['lastSeen'] ?? null) ? $device['lastSeen'] : null,
            ];
        }

        return $devices;
    }

    /**
     * Registers the delivery reports (one webhook per event, with a fixed id:
     * registering again replaces it).
     *
     * @return list<string> the events registered
     */
    public function registerWebhooks(string $url): array
    {
        $this->assertConfigured();
        $registered = [];

        foreach (self::EVENTS as $event) {
            $response = $this->request()->post($this->endpoint('webhooks'), [
                'id' => 'supabase-'.str_replace(':', '-', $event),
                'url' => $url,
                'event' => $event,
            ]);

            $this->assertOk($response);
            $registered[] = $event;
        }

        return $registered;
    }

    /**
     * Gives the phone the key the reports are signed with (Settings >
     * Webhooks > Signing Key). Not possible through the cloud server of the
     * project; false when the gateway refuses it, the key then has to be
     * typed in the application.
     */
    public function pushSigningKey(string $key): bool
    {
        $this->assertConfigured();

        try {
            $response = $this->request()->patch($this->endpoint('settings'), ['webhooks' => ['signing_key' => $key]]);
        } catch (Throwable) {
            return false;
        }

        return $response->successful();
    }

    private function request(): PendingRequest
    {
        $options = $this->guard->options($this->endpoint('health'));

        return $this->http
            ->withBasicAuth($this->setting('username'), $this->setting('password'))
            ->withoutRedirecting()
            ->withOptions($options)
            ->acceptJson()
            ->asJson()
            ->timeout((int) $this->config->get('supabase-auth.sms.timeout', 10));
    }

    private function assertConfigured(): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('The Android SMS gateway is not configured.');
        }
    }

    private function assertOk(Response $response): void
    {
        if ($response->status() >= 300 || $response->failed()) {
            throw new RuntimeException('The Android SMS gateway answered HTTP '.$response->status().'.');
        }
    }

    private function setting(string $key): string
    {
        return trim((string) $this->config->get('supabase-auth.sms.android_gateway.'.$key, ''));
    }
}
