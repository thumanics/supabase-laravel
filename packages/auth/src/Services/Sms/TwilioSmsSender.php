<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Sms;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;
use SupabaseLaravel\Auth\Contracts\SmsSender;

/**
 * Twilio, through its REST API (no SDK): POST /Accounts/{sid}/Messages.json
 * with the account SID and its auth token. The sender is a phone number
 * (`from`) or a messaging service (`messaging_service_sid`).
 */
class TwilioSmsSender implements SmsSender
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly Repository $config,
    ) {}

    public function send(string $phone, string $message): void
    {
        $sid = (string) $this->config->get('supabase-auth.sms.twilio.account_sid');
        $token = (string) $this->config->get('supabase-auth.sms.twilio.auth_token');
        $from = (string) $this->config->get('supabase-auth.sms.twilio.from');
        $service = (string) $this->config->get('supabase-auth.sms.twilio.messaging_service_sid');

        if ($sid === '' || $token === '' || ($from === '' && $service === '')) {
            throw new RuntimeException('Twilio is not configured (account SID, auth token and a sender are required).');
        }

        $response = $this->http
            ->withBasicAuth($sid, $token)
            ->asForm()
            ->timeout((int) $this->config->get('supabase-auth.sms.timeout', 10))
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", array_filter([
                'To' => $phone,
                'Body' => $message,
                'From' => $service === '' ? $from : null,
                'MessagingServiceSid' => $service === '' ? null : $service,
            ]));

        if ($response->failed()) {
            throw new RuntimeException('Twilio refused the message (HTTP '.$response->status().').');
        }
    }
}
