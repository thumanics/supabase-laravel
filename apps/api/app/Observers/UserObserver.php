<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\Users\HandleBlockStatusChange;
use App\Models\User;
use App\Services\NotificationService;
use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rls\RlsManager;
use WeakMap;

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
     * is_blocked before the first block change, per transaction record (the
     * one DB::afterCommit() attaches to) then per user id. Static: Laravel
     * builds a new observer for every event. Weak keys: the state lives
     * exactly as long as its transaction record, so a commit, a rollback or
     * a failed commit can never leave an entry behind that would make a later
     * block skip its consequences.
     *
     * @var WeakMap<DatabaseTransactionRecord, array<int|string, bool>>|null
     */
    private static ?WeakMap $stateBeforeTransaction = null;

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
     * Only the first change of a user in a transaction record registers the
     * deferred work, with the state it saw. Outside a transaction the work
     * runs at once against this write's previous value. Fails closed: when in
     * doubt (a savepoint rolled back, nested records), a record registers its
     * own work, so a net block always reaches HandleBlockStatusChange.
     */
    private function blockStatusChanged(User $user): void
    {
        $wasBlocked = (bool) $user->getOriginal('is_blocked');
        $author = $this->author();

        /** @var DatabaseTransactionRecord|null $transaction */
        $transaction = app('db.transactions')->callbackApplicableTransactions()->last();

        if ($transaction !== null) {
            self::$stateBeforeTransaction ??= new WeakMap;
            $seen = self::$stateBeforeTransaction[$transaction] ?? [];

            if (array_key_exists($user->getKey(), $seen)) {
                return;
            }

            $seen[$user->getKey()] = $wasBlocked;
            self::$stateBeforeTransaction[$transaction] = $seen;
        }

        $this->afterCommit(function () use ($user, $wasBlocked, $author): void {
            // A fresh instance: outside a transaction this runs inside the
            // `updated` event, before the model synced its original
            // attributes; saving $user here would write is_blocked again and
            // re-enter this observer.
            $fresh = $user->fresh();

            if ($fresh === null || $fresh->isBlocked() === $wasBlocked) {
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
