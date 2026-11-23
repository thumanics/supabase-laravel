<?php

declare(strict_types=1);

namespace App\Services\AuthHooks;

use App\Models\SmsMessage;
use App\Services\Sms\DispatchingSmsSender;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsRateLimited;
use SupabaseLaravel\Auth\Contracts\PurposeAwareSmsSender;
use SupabaseLaravel\Auth\Exceptions\SmsDeliveryFailed;

/**
 * The SmsSender of the application once the hooks exist: with `send_sms`
 * on, the hook sends the text message instead of the providers of Studio >
 * SMS. The message is still logged (provider `hook`, the number masked, no
 * body for a sign-in code) and counted by the hourly caps before the hook is
 * called: a cap that is reached refuses it, hook or not. When the hook
 * fails, the message is refused or handed to the providers, as the hook is
 * configured.
 */
class HookedSmsSender implements PurposeAwareSmsSender
{
    /** What the SMS log names as the provider of a message the hook sent. */
    public const PROVIDER = 'hook';

    public function __construct(
        private readonly AuthHooks $hooks,
        private readonly DispatchingSmsSender $providers,
        private readonly SmsDispatcher $dispatcher,
    ) {}

    public function send(string $phone, string $message): void
    {
        $this->sendFor(SmsMessage::OTHER, $phone, $message);
    }

    /**
     * @throws SmsRateLimited when a cap is reached (the hook is not called)
     * @throws SmsDeliveryFailed
     */
    public function sendFor(string $purpose, string $phone, string $message): void
    {
        if (! $this->hooks->enabled(AuthHooks::SEND_SMS)) {
            $this->providers->sendFor($purpose, $phone, $message);

            return;
        }

        $logged = $this->dispatcher->open($phone, $message, $purpose, self::PROVIDER);

        try {
            $answer = $this->hooks->dispatch(AuthHooks::SEND_SMS, [
                'metadata' => AuthHooks::metadata(AuthHooks::SEND_SMS),
                'sms' => ['phone' => $phone, 'message' => $message, 'purpose' => $purpose],
            ]);
        } catch (AuthHookRefused $refused) {
            $failure = new SmsDeliveryFailed('The send_sms hook failed.', null, true, $refused);
            $this->dispatcher->fail($logged, $failure);

            throw $failure;
        }

        if ($answer === null) {
            // The same logged message, already counted: only its provider changes.
            $this->dispatcher->dispatch($logged, $phone, $message);

            return;
        }

        $this->dispatcher->sent($logged);
    }
}
