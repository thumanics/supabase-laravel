<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Actions\Activity\RecordModelActivity;
use App\Actions\Users\HandleBlockStatusChange;
use App\Models\User;
use App\Services\Tokens\AccessTokens;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Events\Dispatcher;
use SupabaseLaravel\Auth\Events\FactorsReset;
use SupabaseLaravel\Auth\Events\SessionRevokedByAdmin;
use SupabaseLaravel\Auth\Events\UserBanned;
use SupabaseLaravel\Auth\Events\UserInvited;
use SupabaseLaravel\Auth\Events\UserUnbanned;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Administrative actions of packages/auth on an account (/auth/v1/admin/*:
 * invitation, session revocation, MFA reset, temporary ban) → activity log
 * of the administrator (spatie/laravel-activitylog, listed by
 * ActivityLogController), on top of the package's own auth_audit_log.
 *
 * A ban also closes what the application owns for the account (Sanctum
 * tokens, second-factor state, realtime subscriptions and websocket
 * connections): the same work as a permanent block, HandleBlockStatusChange.
 * The device sessions are already revoked by the package (BanService).
 */
final class RecordUserAdministration
{
    public function __construct(
        private readonly RecordModelActivity $activity,
        private readonly HandleBlockStatusChange $blockStatus,
    ) {}

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            UserInvited::class => 'onInvited',
            SessionRevokedByAdmin::class => 'onSessionsRevoked',
            FactorsReset::class => 'onFactorsReset',
            UserBanned::class => 'onBanned',
            UserUnbanned::class => 'onUnbanned',
        ];
    }

    public function onInvited(UserInvited $event): void
    {
        $this->record('invited', $event->user, $event->by, $event->reinvited ? 'User invited again' : 'User invited');
    }

    public function onSessionsRevoked(SessionRevokedByAdmin $event): void
    {
        if ($event->user instanceof User) {
            app(AccessTokens::class)->revokeAllFor($event->user, 'sessions_revoked');
        }

        $this->record('sessions_revoked', $event->user, $event->by, "{$event->count} session(s) revoked by an administrator");
    }

    public function onFactorsReset(FactorsReset $event): void
    {
        if ($event->user instanceof User) {
            app(AccessTokens::class)->revokeAllFor($event->user, 'factors_reset');
        }

        $this->record('mfa_reset', $event->user, $event->by, 'MFA factors reset by an administrator');
    }

    public function onBanned(UserBanned $event): void
    {
        if ($event->user instanceof User) {
            $this->blockStatus->closeAccess($event->user);
        }

        $this->record('banned', $event->user, $event->by, 'User banned until '.$event->until->toIso8601String());
    }

    public function onUnbanned(UserUnbanned $event): void
    {
        $this->record('unbanned', $event->user, $event->by, 'User unbanned');
    }

    /**
     * @param  'invited'|'banned'|'unbanned'|'mfa_reset'|'sessions_revoked'  $event
     */
    private function record(string $event, Authenticatable $subject, ?Authenticatable $by, string $description): void
    {
        if (! $subject instanceof User || ! $by instanceof User) {
            return;
        }

        // activity_log has no INSERT policy for the requester's role.
        Rls::asService(fn () => $this->activity->execute($event, $subject, $by, $description));
    }
}
