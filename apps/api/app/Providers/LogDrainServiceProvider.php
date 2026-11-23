<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\AuthHooks\HookedSmsSender;
use App\Services\Studio\LogDrains\DestinationGuard;
use App\Services\Studio\LogDrains\DnsHostResolver;
use App\Services\Studio\LogDrains\HostResolver;
use App\Services\Studio\LogDrains\LogDrainBuffer;
use App\Services\Studio\LogDrains\OutboundUrlPinning;
use Illuminate\Support\ServiceProvider;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Auth\Contracts\OutboundUrlGuard;
use SupabaseLaravel\Auth\Contracts\SmsSender;
use SupabaseLaravel\Auth\Models\AuditLog;
use Throwable;

/**
 * Studio > Log drains: the sources that are not the Monolog handler.
 * The activity log (studio and auth audit trail of spatie) and the audit
 * trail of the auth package append to the buffer when they are written; the
 * buffer decides whether any enabled drain wants them and never throws.
 */
class LogDrainServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(HostResolver::class, DnsHostResolver::class);
        $this->app->bind(DestinationGuard::class, fn ($app): DestinationGuard => new DestinationGuard($app->make(HostResolver::class)));
        // Addresses called by packages/auth (the SMS gateway): same rules,
        // checked and pinned when the request leaves.
        $this->app->bind(OutboundUrlGuard::class, OutboundUrlPinning::class);
        // Sign-in codes and alerts go through the SMS log and the provider order
        // (Studio > SMS, DispatchingSmsSender), unless the `send_sms` auth hook
        // is on and sends them itself.
        $this->app->bind(SmsSender::class, HookedSmsSender::class);
    }

    public function boot(): void
    {
        LogDrainBuffer::forgetActive();

        $activity = (string) config('activitylog.activity_model', Activity::class);

        if (class_exists($activity)) {
            $activity::created(static function ($entry): void {
                try {
                    LogDrainBuffer::push('activity', 200, (string) $entry->description, [
                        'log_name' => $entry->log_name,
                        'event' => $entry->event,
                        'subject_type' => $entry->subject_type,
                        'subject_id' => $entry->subject_id,
                        'causer_type' => $entry->causer_type,
                        'causer_id' => $entry->causer_id,
                        'properties' => $entry->properties?->toArray() ?? [],
                    ]);
                } catch (Throwable) {
                    // Never break the action that was audited.
                }
            });
        }

        AuditLog::created(static function (AuditLog $entry): void {
            try {
                $failed = str_contains((string) $entry->event, 'failed') || str_contains((string) $entry->event, 'reuse');

                LogDrainBuffer::push('auth', $failed ? 300 : 200, (string) $entry->event, [
                    'event' => $entry->event,
                    'user_id' => $entry->user_id,
                    'ip' => $entry->ip,
                    'user_agent' => $entry->user_agent,
                    'payload' => $entry->payload ?? [],
                ]);
            } catch (Throwable) {
                // Never break the sign-in that was audited.
            }
        });
    }
}
