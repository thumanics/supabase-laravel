<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Sms;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;
use SupabaseLaravel\Auth\Contracts\SmsSender;

/**
 * A phone of yours as the gateway: the open-source "SMS Gateway for
 * Android" (https://docs.sms-gate.app) in local server mode. The message
 * leaves with the SIM card of that phone: POST {url}/message with the
 * credentials the application shows (Basic authentication).
 *
 * The phone is reached over the local network, in plain HTTP: keep it on a
 * network only the server shares.
 */
class AndroidGatewaySmsSender implements SmsSender
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly Repository $config,
    ) {}

    public function send(string $phone, string $message): void
    {
        $url = rtrim((string) $this->config->get('supabase-auth.sms.android_gateway.url'), '/');
        $username = (string) $this->config->get('supabase-auth.sms.android_gateway.username');
        $password = (string) $this->config->get('supabase-auth.sms.android_gateway.password');
        $sim = (int) $this->config->get('supabase-auth.sms.android_gateway.sim_number', 0);

        if ($url === '' || $username === '' || $password === '') {
            throw new RuntimeException('The Android SMS gateway is not configured (URL, username and password are required).');
        }

        $response = $this->http
            ->withBasicAuth($username, $password)
            ->asJson()
            ->timeout((int) $this->config->get('supabase-auth.sms.timeout', 10))
            ->post($url.'/message', array_filter([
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
