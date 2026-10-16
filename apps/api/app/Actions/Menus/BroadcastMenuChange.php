<?php

declare(strict_types=1);

namespace App\Actions\Menus;

use App\Models\Menu;
use App\Models\User;
use App\Notifications\MenuUpdatedNotification;
use Illuminate\Support\Facades\Notification;

/**
 * Tells every connected client that the sidebar changed, with the full,
 * ordered menu list so the client does not have to refetch it.
 *
 * Triggered by App\Observers\MenuObserver after the write is committed, so
 * it runs for every path that writes a `menus` row through Eloquent: /api
 * (ManageMenuController), /rest/v1/menus and the module menu synchronisation.
 */
final class BroadcastMenuChange
{
    /**
     * @param  'created'|'updated'|'deleted'  $action
     * @param  int  $excludeUserId  author of the change (0 when none), whose client already knows
     */
    public function execute(string $action, int $excludeUserId): void
    {
        $notification = new MenuUpdatedNotification(Menu::with('category')->orderBy('order')->get(), $action, $excludeUserId);

        // By chunks of models: the former Notification::send(User::cursor(), ...)
        // handed the whole LazyCollection over as ONE notifiable.
        User::query()->chunkById(500, function ($users) use ($notification): void {
            Notification::send($users, $notification);
        });
    }
}
