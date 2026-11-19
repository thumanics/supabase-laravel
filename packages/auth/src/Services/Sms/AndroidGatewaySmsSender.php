<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Sms;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use SupabaseLaravel\Auth\Contracts\OutboundUrlGuard;
use SupabaseLaravel\Auth\Contracts\TrackedSmsSender;
use SupabaseLaravel\Auth\Exceptions\SmsDeliveryFailed;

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
class AndroidGatewaySmsSender implements TrackedSmsSender
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly Repository $config,
        private readonly ?OutboundUrlGuard $guard = null,
    ) {}

    public function send(string $phone, string $message): void
    {
        $this->sendTracked($phone, $message);
    }

    /**
     * Returns the `id` the gateway gave the message (the `messageId` of its
     * webhooks `sms:sent`, `sms:delivered` and `sms:failed`).
     */
    public function sendTracked(string $phone, string $message, ?string $messageId = null): ?string
    {
        $url = rtrim((string) $this->config->get('supabase-auth.sms.android_gateway.url'), '/');
        $username = (string) $this->config->get('supabase-auth.sms.android_gateway.username');
        $password = (string) $this->config->get('supabase-auth.sms.android_gateway.password');
        $path = (string) ($this->config->get('supabase-auth.sms.android_gateway.path') ?: '/message');
        $sim = (int) $this->config->get('supabase-auth.sms.android_gateway.sim_number', 0);

        if ($url === '' || $username === '' || $password === '') {
            throw new SmsDeliveryFailed('The Android SMS gateway is not configured (URL, username and password are required).');
        }

        $endpoint = $url.'/'.ltrim($path, '/');

        // Checked (and pinned) when sent, not only when saved; never
        // redirected, so the credentials only go to the checked host.
        $options = $this->guard?->options($endpoint) ?? [];

        try {
            $response = $this->http
                ->withBasicAuth($username, $password)
                ->withoutRedirecting()
                ->withOptions($options)
                ->asJson()
                ->timeout((int) $this->config->get('supabase-auth.sms.timeout', 10))
                ->post($endpoint, array_filter([
                    'id' => $messageId,
                    // The webhooks sms:sent, sms:delivered and sms:failed (Studio > SMS).
                    'withDeliveryReport' => true,
                    'textMessage' => ['text' => $message],
                    'phoneNumbers' => [$phone],
                    // A code nobody can use any more is not worth sending late.
                    'ttl' => max(60, (int) $this->config->get('supabase-auth.sms.ttl_seconds', 300)),
                    'simNumber' => $sim >= 1 && $sim <= 3 ? $sim : null,
                ]));
        } catch (ConnectionException) {
            throw new SmsDeliveryFailed('The Android SMS gateway could not be reached.', null, true);
        }

        // The same id was already accepted (an earlier attempt that timed out): nothing more to send.
        if ($response->status() === 409 && $messageId !== null) {
            return $messageId;
        }

        // A 3xx is a refusal (redirects are never followed), not a success.
        if ($response->failed() || $response->status() >= 300) {
            throw SmsDeliveryFailed::forStatus('The Android SMS gateway', $response->status());
        }

        $id = $response->json('id');

        return is_string($id) && $id !== '' ? $id : null;
    }
}
