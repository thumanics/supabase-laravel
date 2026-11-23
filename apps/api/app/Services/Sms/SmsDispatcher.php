<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Jobs\SendSmsMessage;
use App\Models\SmsMessage;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Contracts\TrackedSmsSender;
use SupabaseLaravel\Auth\Exceptions\SmsDeliveryFailed;
use Throwable;

/**
 * Every text message of the platform leaves through here (sign-in codes,
 * alerts, tests).
 *
 * - The message is logged first (sms_messages): the number masked and hashed,
 *   never in clear; the body of a sign-in code never; other bodies cut to
 *   160 characters.
 * - Providers are tried in the configured order (SmsProviders::order()); the
 *   next one is tried at once when one fails.
 * - A sign-in code (`otp`) and a `test` are sent now, in the request: a code
 *   that arrives late is useless and an administrator waits for the answer.
 *   Anything else is queued (SendSmsMessage, payload encrypted) and retried
 *   with a backoff when the failure is transient (timeout, 5xx, 429).
 * - Two caps protect the SIM card and the bill: per number
 *   (studio.sms.recipient_hourly_cap) and for everything together
 *   (studio.sms.global_hourly_cap, 0 = no limit). A refused message is logged
 *   as failed with the error `rate_limited`.
 */
class SmsDispatcher
{
    public const BODY_LIMIT = 160;

    private const GLOBAL_KEY = 'studio.sms.cap.global';

    public function __construct(
        private readonly SmsProviders $providers,
        private readonly Config $config,
    ) {}

    /**
     * @throws SmsRateLimited when a cap is reached (nothing is sent)
     * @throws SmsDeliveryFailed when a message sent now could not be taken by any provider
     */
    public function send(string $phone, string $body, string $purpose = SmsMessage::OTHER): SmsMessage
    {
        return $this->dispatch($this->open($phone, $body, $purpose), $phone, $body);
    }

    /**
     * Logs a message that is about to leave and counts it against the caps,
     * whoever sends it afterwards: the providers (dispatch()) or the
     * `send_sms` hook, which names itself as the provider.
     *
     * @throws SmsRateLimited when a cap is reached (the message is logged as failed)
     */
    public function open(string $phone, string $body, string $purpose = SmsMessage::OTHER, ?string $provider = null): SmsMessage
    {
        $purpose = in_array($purpose, SmsMessage::PURPOSES, true) ? $purpose : SmsMessage::OTHER;

        $message = SmsMessage::query()->create([
            'provider' => $provider ?? $this->providers->order()[0] ?? SmsProviders::LOG,
            'recipient_masked' => SmsMessage::mask($phone),
            'recipient_hash' => SmsMessage::hashOf($phone),
            'purpose' => $purpose,
            'status' => SmsMessage::QUEUED,
            'body' => $purpose === SmsMessage::OTP ? null : mb_substr($body, 0, self::BODY_LIMIT),
            'attempts' => 0,
        ]);

        if ($this->limited($message)) {
            $this->fail($message, new SmsRateLimited('rate_limited'));

            throw new SmsRateLimited('The SMS limit of this hour is reached.');
        }

        $this->hit($message);

        return $message;
    }

    /**
     * Hands an opened message to the providers: now for a sign-in code and
     * a test, queued otherwise.
     *
     * @throws SmsDeliveryFailed when a message sent now could not be taken by any provider
     */
    public function dispatch(SmsMessage $message, string $phone, string $body): SmsMessage
    {
        if ($message->purpose === SmsMessage::OTP || $message->purpose === SmsMessage::TEST) {
            try {
                $this->deliver($message, $phone, $body);
            } catch (SmsDeliveryFailed $e) {
                $this->fail($message, $e);

                throw $e;
            }

            return $message;
        }

        SendSmsMessage::dispatch($message->id, $phone, $body);

        return $message;
    }

    /**
     * The message left by another way than the providers (the `send_sms` hook).
     */
    public function sent(SmsMessage $message): void
    {
        $message->forceFill(['status' => SmsMessage::SENT, 'attempts' => $message->attempts + 1, 'sent_at' => now()])->save();
    }

    /**
     * Tries the providers in order until one takes the message, and records
     * the outcome. Throws when none did: the exception is transient when at
     * least one failure was (a later attempt may succeed).
     *
     * @throws SmsDeliveryFailed
     */
    public function deliver(SmsMessage $message, string $phone, string $body): void
    {
        $order = $this->providers->order();
        $transient = false;
        $failures = [];

        foreach ($order as $name) {
            $message->forceFill(['provider' => $name, 'attempts' => $message->attempts + 1]);

            try {
                if (! $this->providers->configured($name)) {
                    throw new SmsDeliveryFailed('Not configured.');
                }

                $sender = $this->providers->make($name);
                if ($sender instanceof TrackedSmsSender) {
                    $id = $sender->sendTracked($phone, $body, $name === SmsProviders::ANDROID_GATEWAY ? $message->id : null);
                } else {
                    $sender->send($phone, $body);
                    $id = null;
                }

                $message->forceFill([
                    'status' => SmsMessage::SENT,
                    'provider_message_id' => $id,
                    'sent_at' => now(),
                    // A fallback that worked still shows why the first provider did not.
                    'error' => $failures === [] ? null : $this->scrub(implode(' | ', $failures)),
                ])->save();

                return;
            } catch (Throwable $e) {
                $transient = $transient || ($e instanceof SmsDeliveryFailed && $e->transient);
                $failures[] = $name.': '.$e->getMessage();
                $message->forceFill(['error' => $this->scrub(implode(' | ', $failures))])->save();
            }
        }

        throw new SmsDeliveryFailed($this->scrub(implode(' | ', $failures)) ?: 'No SMS provider.', null, $transient);
    }

    /**
     * The message could not be sent: failed, with the scrubbed reason.
     */
    public function fail(SmsMessage $message, Throwable $reason): void
    {
        $message->forceFill([
            'status' => SmsMessage::FAILED,
            'failed_at' => now(),
            'error' => $this->scrub($reason->getMessage()),
        ])->save();

        Log::warning('sms: message not sent', ['sms' => $message->id, 'purpose' => $message->purpose, 'provider' => $message->provider]);
    }

    /**
     * The text of an error as it may be stored and shown: no number, no
     * secret, short.
     */
    public function scrub(string $text): string
    {
        $text = preg_replace('/\+?\d[\d\s().-]{5,}\d/', '[number]', $text) ?? '';

        foreach ([
            'supabase-auth.sms.android_gateway.password',
            'supabase-auth.sms.android_gateway.username',
            'supabase-auth.sms.twilio.auth_token',
            'studio.sms.webhook_signing_key',
        ] as $key) {
            $secret = (string) $this->config->get($key, '');

            if (strlen($secret) >= 4) {
                $text = str_replace($secret, '[secret]', $text);
            }
        }

        return Str::limit(trim($text), 200, '…');
    }

    /**
     * The caps protect the SIM from what anyone can trigger (sign-in codes,
     * other application messages). Each purpose has its own budgets, so
     * that a flood of anonymous code requests never uses up the allowance
     * of the other messages; alerts (the platform's own, to the numbers an
     * administrator chose) and tests (an administrator, behind reauth and a
     * throttle) are never capped here: an outage must still be reported.
     */
    private function limited(SmsMessage $message): bool
    {
        if (! $this->capped($message)) {
            return false;
        }

        $global = (int) $this->config->get('studio.sms.global_hourly_cap', 0);
        $recipient = (int) $this->config->get('studio.sms.recipient_hourly_cap', 0);

        return ($global > 0 && RateLimiter::tooManyAttempts($this->globalKey($message), $global))
            || ($recipient > 0 && RateLimiter::tooManyAttempts($this->recipientKey($message), $recipient));
    }

    private function hit(SmsMessage $message): void
    {
        if (! $this->capped($message)) {
            return;
        }

        if ((int) $this->config->get('studio.sms.global_hourly_cap', 0) > 0) {
            RateLimiter::hit($this->globalKey($message), 3600);
        }

        if ((int) $this->config->get('studio.sms.recipient_hourly_cap', 0) > 0) {
            RateLimiter::hit($this->recipientKey($message), 3600);
        }
    }

    private function capped(SmsMessage $message): bool
    {
        return ! in_array($message->purpose, [SmsMessage::ALERT, SmsMessage::TEST], true);
    }

    private function globalKey(SmsMessage $message): string
    {
        return self::GLOBAL_KEY.'.'.$message->purpose;
    }

    private function recipientKey(SmsMessage $message): string
    {
        return 'studio.sms.cap.to.'.$message->purpose.'.'.$message->recipient_hash;
    }
}
