<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Events\PartnerBlockStatusUpdated;
use App\Models\Conversation;
use App\Models\User;
use App\Notifications\sendEmailNotification;
use App\Notifications\UserBlockedNotification;
use App\Services\NotificationService;
use App\Services\Tokens\AccessTokens;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Consequences of `users.is_blocked` changing, whatever the path that changed
 * it (POST /api/users/{slug}/block|unblock|toggle-block, PATCH /api/users or
 * /rest/v1/users by an administrator). Called by App\Observers\UserObserver
 * once the write is committed.
 *
 * Moved from UsersController::blockUser/unblockUser/toggleBlock.
 */
final class HandleBlockStatusChange
{
    /**
     * @param  User|null  $actor  authenticated author of the change (null from the console / a job)
     */
    public function execute(User $user, bool $isBlocked, ?User $actor): void
    {
        if ($isBlocked) {
            $this->closeAccess($user);
        }

        $user->notify(new UserBlockedNotification($user, $isBlocked));
        $user->notify(new sendEmailNotification(
            $isBlocked ? 'account_blocked' : 'unaccount_blocked',
            $user,
            config('app.url_frontend'),
            $user->getLocale(),
        ));

        if ($actor !== null) {
            $names = ['first_name' => $user->first_name, 'last_name' => $user->last_name];
            NotificationService::sendNotificationToUser($actor, __($isBlocked ? 'user.blocked' : 'user.unblocked', $names));
        }

        $this->notifyConversationPartners($user, $isBlocked);
    }

    /**
     * What an account that may no longer sign in loses at once: API tokens,
     * second-factor state, realtime subscriptions and open websocket
     * connections. Shared by the permanent block (is_blocked) and the
     * temporary ban (users.banned_until, App\Listeners\RecordUserAdministration).
     */
    public function closeAccess(User $user): void
    {
        $this->endSessions($user);
        $this->terminateConnections($user);
    }

    /**
     * A blocked account loses its API tokens, its second-factor state and its
     * realtime row subscriptions at once. Written here rather than through
     * ResponseServer, an HTTP helper that swallowed any failure into an
     * ignored response: an error now reaches the caller instead of leaving
     * the account signed in.
     *
     * The subscription purge is an economy, not the guarantee: the realtime
     * dispatcher checks the account state again before every broadcast.
     */
    private function endSessions(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();
            app(AccessTokens::class)->revokeAllFor($user, 'blocked');
            // The sessions of packages/auth too (cookie and token sessions,
            // with their refresh tokens): a blocked account kept renewing JWTs.
            app(SessionManager::class)->revokeAll($user, null, 'blocked');
            $user->forceFill(['otp_status_auth' => 0])->save();
            activity()->event('logout')->causedBy($user)->log('logged out');
            Rls::asService(fn () => Realtime::forgetUser($user->id));
        });
    }

    /**
     * Close the websocket connections the account signed in with (Pusher
     * `terminate_connections`, after the commit): the client cannot sign in
     * again, /api/broadcasting/user-auth refuses a blocked account. A realtime
     * server that is down must not keep the account unblocked: logged, not thrown.
     */
    private function terminateConnections(User $user): void
    {
        try {
            Realtime::terminateConnections($user->id);
        } catch (\Throwable $e) {
            Log::warning("Could not terminate the realtime connections of user {$user->id}: {$e->getMessage()}", [
                'exception' => $e,
            ]);
        }
    }

    private function notifyConversationPartners(User $user, bool $isBlocked): void
    {
        $conversations = Conversation::whereHas('participants', function ($query) use ($user): void {
            $query->where('user_id', $user->id);
        })->get();

        foreach ($conversations as $conversation) {
            event(new PartnerBlockStatusUpdated($user, $isBlocked, $conversation));
        }

        Log::info('Notified '.$conversations->count()." conversations about user {$user->id} block status change: ".($isBlocked ? 'blocked' : 'unblocked'));
    }
}
