<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\Users\HandleBlockStatusChange;
use App\Models\User;
use App\Services\NotificationService;
use Closure;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rls\RlsManager;

/**
 * Notifications tied to a `users` row, whatever the endpoint that wrote it
 * (/api/users, the block endpoints, /rest/v1/users):
 *
 * - created / profile updated / deleted: "user created / updated / deleted"
 *   to the authenticated author. Formerly sent by UsersResource when it was
 *   rendered for a POST/PUT/PATCH/DELETE request, which /rest/v1 never does
 *   (and which also fired on any POST answering with a user).
 * - is_blocked changed: token revocation and the block / unblock
 *   notifications (HandleBlockStatusChange), formerly in UsersController.
 *
 * Rules:
 * - No authenticated author (seeders, factories, console, queue workers,
 *   self-registration): no acknowledgement, as before.
 * - Only PROFILE_COLUMNS count as a profile update: login, OTP, password,
 *   e-mail verification and photo processing (ProcessUserFiles) write
 *   technical columns and never notified; is_blocked has its own messages.
 * - The change and its author are read when the event fires; the work is
 *   deferred with DB::afterCommit() (nothing for a rolled back write). Not
 *   ShouldHandleEventsAfterCommit: a deferred handler would get the model as
 *   it is at commit time, after later save() calls reset wasChanged().
 * - The work runs under the service role: it is system work and touches
 *   tables the requester's `authenticated` role has no grant on.
 */
final class UserObserver
{
    /** @var list<string> */
    private const PROFILE_COLUMNS = ['first_name', 'last_name', 'email', 'birthday', 'phone', 'country_id'];

    /**
     * is_blocked before the first block change of the running transaction,
     * per user id. Static: Laravel builds a new observer for every event.
     *
     * @var array<int|string, bool>
     */
    private static array $stateBeforeTransaction = [];

    public function __construct(
        private readonly HandleBlockStatusChange $blockStatusChanged,
        private readonly RlsManager $rls,
    ) {}

    public function created(User $user): void
    {
        $this->acknowledge('user.created');
    }

    public function updated(User $user): void
    {
        // A write that blocks or unblocks the account is acknowledged as such
        // ("user blocked"), even when it also changes the profile: one
        // message per write, not "blocked" and "updated" on top of it.
        if ($user->wasChanged('is_blocked')) {
            $this->blockStatusChanged($user);

            return;
        }

        if ($user->wasChanged(self::PROFILE_COLUMNS)) {
            $this->acknowledge('user.updated');
        }
    }

    public function deleted(User $user): void
    {
        $this->acknowledge('user.deleted');
    }

    /**
     * The consequences follow the NET change of the transaction: the state
     * committed, read again once the transaction is over, against the state
     * before its FIRST block change. Comparing each write with its own
     * previous value would report "unblocked" for a transaction that blocks
     * then unblocks the account, although nothing changed in the end.
     *
     * Only the first change of a user registers the deferred work; the state
     * it saw is kept in $stateBeforeTransaction until the transaction commits
     * or rolls back. Outside a transaction the work runs at once.
     */
    private function blockStatusChanged(User $user): void
    {
        $userId = $user->getKey();

        if (array_key_exists($userId, self::$stateBeforeTransaction)) {
            return;
        }

        self::$stateBeforeTransaction[$userId] = (bool) $user->getOriginal('is_blocked');
        $author = $this->author();

        DB::afterRollBack(static function () use ($userId): void {
            unset(self::$stateBeforeTransaction[$userId]);
        });

        $this->afterCommit(function () use ($user, $userId, $author): void {
            $wasBlocked = self::$stateBeforeTransaction[$userId] ?? null;
            unset(self::$stateBeforeTransaction[$userId]);

            // A fresh instance: outside a transaction this runs inside the
            // `updated` event, before the model synced its original
            // attributes; saving $user here would write is_blocked again and
            // re-enter this observer.
            $fresh = $user->fresh();

            if ($wasBlocked === null || $fresh === null || $fresh->isBlocked() === $wasBlocked) {
                return;
            }

            $this->blockStatusChanged->execute($fresh, $fresh->isBlocked(), $author);
        });
    }

    private function acknowledge(string $translationKey): void
    {
        $author = $this->author();

        if ($author === null) {
            return;
        }

        // Translated now, in the author's request locale.
        $message = __($translationKey);
        $this->afterCommit(fn () => NotificationService::sendNotificationToUser($author, $message));
    }

    private function afterCommit(Closure $work): void
    {
        DB::afterCommit(fn () => $this->rls->asService($work));
    }

    private function author(): ?User
    {
        $author = auth()->user();

        return $author instanceof User ? $author : null;
    }
}
