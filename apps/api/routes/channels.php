<?php

use App\Events\BackupCompletedNotification;
use App\Models\Menu;
use App\Models\User;
use App\Notifications\MenuUpdatedNotification;
use App\Services\OrionPolicyService;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('user.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});
Broadcast::channel('user-unreadcount.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

// Canal pour les messages d'une conversation spécifique
Broadcast::channel('chat.{conversationId}', function ($user, $conversationId) {
    // Vérifier si l'utilisateur fait partie de cette conversation
    return $user->conversations()->where('conversations.id', $conversationId)->exists();
});
// routes/channels.php

// ... (vos canaux existants, comme chat.{conversationId})

// Canal de présence global pour les utilisateurs en ligne
Broadcast::channel('presence-online-users', function ($user) {
    if ($user) {
        return ['id' => $user->id, 'first_name' => $user->first_name]; // Ou first_name etc.
    }

    return false;
});

Broadcast::channel('job-status.{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
});

/*
| Menu tree changes (MenuUpdatedNotification). Every screen with the sidebar
| listens, so the rule is the one of GET /api/user-menus: a verified account
| that may read menus (MenuPolicy::viewAny). Blocked accounts and pending
| second factors are already refused by the /api/broadcasting/auth route.
*/
Broadcast::channel(MenuUpdatedNotification::CHANNEL, function (User $user): bool {
    return $user->hasVerifiedEmail() && $user->can('viewAny', Menu::class);
});

/*
| Backup outcome (BackupCompletedNotification): administrators only, like the
| /api/backup routes (`role:admin`) and the backup card of the settings screen.
*/
Broadcast::channel(BackupCompletedNotification::CHANNEL, function (User $user): bool {
    return OrionPolicyService::isAdmin($user);
});
