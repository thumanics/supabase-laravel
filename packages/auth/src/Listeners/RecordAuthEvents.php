<?php

namespace SupabaseLaravel\Auth\Listeners;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\PasswordReset;
use SupabaseLaravel\Auth\Services\AuditLogger;

/**
 * Audit entries for the framework events the package does not emit itself.
 */
class RecordAuthEvents
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handleFailed(Failed $event): void
    {
        $this->audit->log(AuditLogger::LOGIN_FAILED, $event->user, null, [
            'guard' => $event->guard,
            'email' => isset($event->credentials['email']) ? (string) $event->credentials['email'] : null,
        ]);
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        $this->audit->log(AuditLogger::PASSWORD_RESET, $event->user);
    }
}
