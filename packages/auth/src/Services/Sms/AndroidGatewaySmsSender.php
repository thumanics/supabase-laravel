<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Sms;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;
use SupabaseLaravel\Auth\Contracts\OutboundUrlGuard;
use SupabaseLaravel\Auth\Contracts\SmsSender;

/**
 * A phone of yours as the gateway: the open-source "SMS Gateway for
 * Android" (https://docs.sms-gate.app). The message leaves with the SIM
 * card of that phone; the credentials are those the application shows
 * (Basic authentication). Two ways to reach it:
 *
 *  - local server mode: POST http://{phone}:8080/message, over the local
 *    network and in plain HTTP (keep it on a network only the server shares);
 *  - private server (production/sms-gateway): POST
 *    {server}/api/3rdparty/v1/messages, the phone fetches the message from
 *    there (`path` in the config).
 */
class AndroidGatewaySmsSender implements SmsSender
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly Repository $config,
        private readonly ?OutboundUrlGuard $guard = null,
    ) {}

    public function send(string $phone, string $message): void
    {
        $url = rtrim((string) $this->config->get('supabase-auth.sms.android_gateway.url'), '/');
        $username = (string) $this->config->get('supabase-auth.sms.android_gateway.username');
        $password = (string) $this->config->get('supabase-auth.sms.android_gateway.password');
        $path = (string) ($this->config->get('supabase-auth.sms.android_gateway.path') ?: '/message');
        $sim = (int) $this->config->get('supabase-auth.sms.android_gateway.sim_number', 0);

        if ($url === '' || $username === '' || $password === '') {
            throw new RuntimeException('The Android SMS gateway is not configured (URL, username and password are required).');
        }

        $endpoint = $url.'/'.ltrim($path, '/');

        // Checked (and pinned) when sent, not only when saved; never
        // redirected, so the credentials only go to the checked host.
        $options = $this->guard?->options($endpoint) ?? [];

        $response = $this->http
            ->withBasicAuth($username, $password)
            ->withoutRedirecting()
            ->withOptions($options)
            ->asJson()
            ->timeout((int) $this->config->get('supabase-auth.sms.timeout', 10))
            ->post($endpoint, array_filter([
                'textMessage' => ['text' => $message],
                'phoneNumbers' => [$phone],
                // A code nobody can use any more is not worth sending late.
                'ttl' => max(60, (int) $this->config->get('supabase-auth.sms.ttl_seconds', 300)),
                'simNumber' => $sim >= 1 && $sim <= 3 ? $sim : null,
            ]));

        if ($response->failed()) {
            throw new RuntimeException('The Android SMS gateway refused the message (HTTP '.$response->status().').');
        }
    }
}
