<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Sms;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use SupabaseLaravel\Auth\Contracts\TrackedSmsSender;
use SupabaseLaravel\Auth\Exceptions\SmsDeliveryFailed;

/**
 * Twilio, through its REST API (no SDK): POST /Accounts/{sid}/Messages.json
 * with the account SID and its auth token. The sender is a phone number
 * (`from`) or a messaging service (`messaging_service_sid`).
 */
class TwilioSmsSender implements TrackedSmsSender
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly Repository $config,
    ) {}

    public function send(string $phone, string $message): void
    {
        $this->sendTracked($phone, $message);
    }

    /**
     * Returns the `sid` Twilio gave the message (the `MessageSid` of its
     * status callbacks).
     */
    public function sendTracked(string $phone, string $message, ?string $messageId = null): ?string
    {
        $sid = (string) $this->config->get('supabase-auth.sms.twilio.account_sid');
        $token = (string) $this->config->get('supabase-auth.sms.twilio.auth_token');
        $from = (string) $this->config->get('supabase-auth.sms.twilio.from');
        $service = (string) $this->config->get('supabase-auth.sms.twilio.messaging_service_sid');

        if ($sid === '' || $token === '' || ($from === '' && $service === '')) {
            throw new SmsDeliveryFailed('Twilio is not configured (account SID, auth token and a sender are required).');
        }

        try {
            $response = $this->http
                ->withBasicAuth($sid, $token)
                ->asForm()
                ->timeout((int) $this->config->get('supabase-auth.sms.timeout', 10))
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", array_filter([
                    'To' => $phone,
                    'Body' => $message,
                    'From' => $service === '' ? $from : null,
                    'MessagingServiceSid' => $service === '' ? null : $service,
                    // Optional: where Twilio reports the delivery (signed with X-Twilio-Signature).
                    'StatusCallback' => ((string) $this->config->get('supabase-auth.sms.twilio.status_callback')) ?: null,
                ]));
        } catch (ConnectionException) {
            throw new SmsDeliveryFailed('Twilio could not be reached.', null, true);
        }

        if ($response->failed()) {
            throw SmsDeliveryFailed::forStatus('Twilio', $response->status());
        }

        $id = $response->json('sid');

        return is_string($id) && $id !== '' ? $id : null;
    }
}
