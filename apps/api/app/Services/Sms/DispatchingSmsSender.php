<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\SmsMessage;
use SupabaseLaravel\Auth\Contracts\PurposeAwareSmsSender;

/**
 * The SmsSender of the application: what the authentication package (sign-in
 * codes) and the alerts call goes through SmsDispatcher, so that every
 * message is logged, tried provider after provider and counted by the caps.
 */
class DispatchingSmsSender implements PurposeAwareSmsSender
{
    public function __construct(private readonly SmsDispatcher $dispatcher) {}

    public function send(string $phone, string $message): void
    {
        $this->dispatcher->send($phone, $message, SmsMessage::OTHER);
    }

    public function sendFor(string $purpose, string $phone, string $message): void
    {
        $this->dispatcher->send($phone, $message, in_array($purpose, SmsMessage::PURPOSES, true) ? $purpose : SmsMessage::OTHER);
    }
}
