<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Contracts;

/**
 * A sender that wants to know why the message is sent (`otp`, `alert`,
 * `test`, `other`): a sign-in code is sent at once and never kept, whatever
 * else may be retried later. The package passes `otp` for its codes when the
 * bound SmsSender is one of these.
 */
interface PurposeAwareSmsSender extends SmsSender
{
    /**
     * @throws \Throwable when no provider could take the message
     */
    public function sendFor(string $purpose, string $phone, string $message): void;
}
