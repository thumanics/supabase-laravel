<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\Menus\BroadcastMenuChange;
use App\Models\Menu;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use SupabaseLaravel\Rls\RlsManager;

/**
 * Notifications tied to a `menus` row, whatever wrote it (/api/menus,
 * /rest/v1/menus, the module menu synchronisation):
 *
 * - MenuUpdatedNotification to every user (sidebar refresh), formerly sent
 *   by ManageMenuController's Orion hooks;
 * - "menu created / updated / deleted" to the authenticated author, formerly
 *   sent by MenuResource when rendered for a write request, which /rest/v1
 *   never does.
 *
 * Exactly once per created / updated / deleted row:
 * - after commit (ShouldHandleEventsAfterCommit): a /rest/v1 request runs in
 *   one transaction, a rolled back write notifies nobody;
 * - `updated` only fires when a column actually changed;
 * - seeders write menus with query-builder upsert()/update(), which fire no
 *   model event, and run without an author: seeding stays silent;
 * - under the service role: system work, and the recipients are every user,
 *   which the requester's role may not read once `users` gets RLS policies.
 */
final class MenuObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(
        private readonly BroadcastMenuChange $broadcast,
        private readonly RlsManager $rls,
    ) {}

    public function created(Menu $menu): void
    {
        $this->notify('created');
    }

    public function updated(Menu $menu): void
    {
        $this->notify('updated');
    }

    public function deleted(Menu $menu): void
    {
        $this->notify('deleted');
    }

    /**
     * @param  'created'|'updated'|'deleted'  $action
     */
    private function notify(string $action): void
    {
        $author = auth()->user();
        $author = $author instanceof User ? $author : null;

        $this->rls->asService(function () use ($action, $author): void {
            $this->broadcast->execute($action, $author !== null ? (int) $author->id : 0);

            if ($author !== null) {
                NotificationService::sendNotificationToUser($author, __('menus.'.$action));
            }
        });
    }
}
