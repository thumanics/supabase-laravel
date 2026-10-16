<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Events\PartnerBlockStatusUpdated;
use App\Helpers\ResponseServer;
use App\Models\Conversation;
use App\Models\User;
use App\Notifications\sendEmailNotification;
use App\Notifications\UserBlockedNotification;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Log;

/**
 * Consequences of `users.is_blocked` changing, whatever the path that changed
 * it (POST /api/users/{slug}/block|unblock|toggle-block, PATCH /api/users or
 * /rest/v1/users by an administrator). Called by App\Observers\UserObserver
 * once the write is committed.
 *
 * Moved as is from UsersController::blockUser/unblockUser/toggleBlock.
 */
final class HandleBlockStatusChange
{
    /**
     * @param  User|null  $actor  authenticated author of the change (null from the console / a job)
     */
    public function execute(User $user, bool $isBlocked, ?User $actor): void
    {
        // A blocked account loses its API tokens and OTP state immediately.
        if ($isBlocked) {
            ResponseServer::logoutSucessforUserBlocked($user);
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
