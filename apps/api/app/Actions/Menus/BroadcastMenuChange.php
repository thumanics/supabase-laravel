<?php

declare(strict_types=1);

namespace App\Actions\Menus;

use App\Events\MenuTreeChanged;

/**
 * Tells every connected client that the sidebar changed: ONE broadcast on the
 * private `menus` channel, which each client answers by reloading its own
 * menus (GET /api/user-menus).
 *
 * It used to notify every user, one by one, with the whole menu tree, all on
 * that same shared channel: every subscriber received N identical copies per
 * written row.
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
        MenuTreeChanged::dispatch($action, $excludeUserId);
    }
}
