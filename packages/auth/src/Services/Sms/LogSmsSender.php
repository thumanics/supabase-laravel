<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Sms;

use Psr\Log\LoggerInterface;
use SupabaseLaravel\Auth\Contracts\SmsSender;

/**
 * Development driver: nothing is sent, the message is written to the log.
 * Never use it in production: the codes would be readable there.
 */
class LogSmsSender implements SmsSender
{
    public function __construct(private readonly LoggerInterface $log) {}

    public function send(string $phone, string $message): void
    {
        $this->log->info('supabase-auth: SMS not sent (log driver)', ['to' => $phone, 'message' => $message]);
    }
}
