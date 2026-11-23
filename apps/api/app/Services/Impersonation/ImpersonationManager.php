<?php

declare(strict_types=1);

namespace App\Services\Impersonation;

use App\Models\Impersonation;
use App\Models\User;
use App\Notifications\ImpersonationEndedNotification;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Support\AccountBan;

/**
 * Studio > Voir en tant que.
 *
 * Design: the administrator stays signed in with his own cookie session (his
 * auth_sessions row, second factor and CSRF token are untouched). The session
 * only holds the id of an `impersonations` row (SESSION_KEY); while that row
 * is active, ApplyImpersonation swaps the user of the request for the target,
 * so policies, Gate and the `rls` middleware (auth.uid()) all see the target.
 * Ending is forgetting the key: the administrator needs no new login.
 * Nothing the target could use to keep the access exists: no token, no
 * cookie, no password, and the row is checked (ended, expired) on every request.
 */
class ImpersonationManager
{
    public const SESSION_KEY = 'impersonation.id';

    private ?User $actor = null;

    private ?Impersonation $current = null;

    /**
     * @throws ImpersonationException
     */
    public function start(Request $request, User $admin, User $target, string $reason, ?int $minutes = null): Impersonation
    {
        if (! $request->hasSession()) {
            throw new ImpersonationException(__('impersonation.needs_session'), 422, 'impersonation_needs_session');
        }
        if ($request->session()->has(self::SESSION_KEY) || $this->current !== null) {
            throw new ImpersonationException(__('impersonation.nested'), 409, 'impersonation_nested');
        }
        if ($admin->is($target)) {
            throw new ImpersonationException(__('impersonation.self'), 422, 'impersonation_self');
        }
        if ($target->hasRole('admin')) {
            throw new ImpersonationException(__('impersonation.admin_target'), 403, 'impersonation_admin_target');
        }
        if ($target->isBlocked() || AccountBan::isBanned($target)) {
            throw new ImpersonationException(__('impersonation.blocked_target'), 403, 'impersonation_blocked_target');
        }

        $max = (int) config('impersonation.max_minutes', 60);
        $minutes = max(1, min($max, $minutes ?? (int) config('impersonation.default_minutes', 15)));

        $record = Impersonation::query()->create([
            'admin_id' => $admin->getKey(),
            'user_id' => $target->getKey(),
            'reason' => $reason,
            'started_at' => now(),
            'expires_at' => now()->addMinutes($minutes),
            'ip' => $request->ip(),
        ]);

        $request->session()->put(self::SESSION_KEY, $record->getKey());

        activity('studio')
            ->causedBy($admin)
            ->performedOn($target)
            ->event('impersonation.started')
            ->withProperties(['impersonation_id' => $record->getKey(), 'reason' => $reason, 'minutes' => $minutes, 'ip' => $request->ip()])
            ->log('impersonation started');

        return $record;
    }

    /**
     * Ends the impersonation of this session (the administrator is back on his
     * own account), logs it and, when configured, notifies the account.
     */
    public function end(Request $request, string $why = 'ended', ?Impersonation $record = null): ?Impersonation
    {
        $record ??= $this->current ?? $this->recordOfSession($request);

        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION_KEY);
        }
        $this->current = null;
        $this->actor = null;

        if ($record === null || $record->ended_at !== null) {
            return $record;
        }

        $record->forceFill(['ended_at' => now(), 'end_reason' => $why])->save();

        $record->loadMissing(['admin', 'user']);
        activity('studio')
            ->causedBy($record->admin)
            ->performedOn($record->user)
            ->event('impersonation.ended')
            ->withProperties(['impersonation_id' => $record->getKey(), 'end_reason' => $why])
            ->log('impersonation ended');

        if ($record->user !== null && (bool) config('impersonation.notify_user', true)) {
            $record->user->notify(new ImpersonationEndedNotification($record));
        }

        return $record;
    }

    public function recordOfSession(Request $request): ?Impersonation
    {
        if (! $request->hasSession()) {
            return null;
        }

        $id = $request->session()->get(self::SESSION_KEY);

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? Impersonation::query()->find((int) $id) : null;
    }

    /** Called by the middleware while a request runs as the target. */
    public function actAs(User $admin, Impersonation $record): void
    {
        $this->actor = $admin;
        $this->current = $record;
    }

    public function clear(): void
    {
        $this->actor = null;
        $this->current = null;
    }

    public function active(): bool
    {
        return $this->current !== null;
    }

    public function current(): ?Impersonation
    {
        return $this->current;
    }

    /** Id of the administrator behind the running request (activity logs carry it), or null. */
    public function actingAdminId(): ?int
    {
        return $this->actor?->getKey();
    }

    /**
     * What /api/authenticate says: `{active, user, expires_at}`.
     *
     * @return array{active: bool, user: array<string, mixed>|null, expires_at: string|null, started_at: string|null}
     */
    public function summary(): array
    {
        $record = $this->current;
        $user = $record?->user;

        return [
            'active' => $record !== null,
            'user' => $user === null ? null : [
                'id' => $user->getKey(),
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
            ],
            'expires_at' => $record?->expires_at->toIso8601String(),
            'started_at' => $record?->started_at->toIso8601String(),
        ];
    }
}
