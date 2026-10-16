<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\Activity\RecordModelActivity;
use App\Actions\Menus\BroadcastMenuChange;
use App\Models\Menu;
use App\Models\User;
use App\Services\NotificationService;
use Closure;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rls\RlsManager;

/**
 * Notifications and activity log tied to a `menus` row, whatever wrote it
 * (/api/menus, /rest/v1/menus, the module menu synchronisation):
 *
 * - MenuTreeChanged, ONE broadcast on the private `menus` channel (sidebar
 *   refresh), formerly sent by ManageMenuController's Orion hooks;
 * - "menu created / updated / deleted" to the authenticated author, and one
 *   activity log entry with the author as causer (RecordModelActivity),
 *   formerly sent and logged by MenuResource when rendered for a write
 *   request, which /rest/v1 never does. Not when the row is written on
 *   behalf of another resource (withoutAuthorAcknowledgement(): the module
 *   menu synchronisation), whose own response already tells the author.
 *
 * Exactly once per created / updated / deleted row:
 * - the author and the acknowledgement choice are read when the event fires,
 *   the work is deferred with DB::afterCommit(): a /rest/v1 request runs in
 *   one transaction, a rolled back write notifies nobody;
 * - `updated` only fires when a column actually changed;
 * - seeders write menus with query-builder upsert()/update(), which fire no
 *   model event, and run without an author: seeding stays silent;
 * - under the service role: system work, which the requester's role may not
 *   be granted once the notification tables get RLS policies.
 */
final class MenuObserver
{
    /** Nesting depth of withoutAuthorAcknowledgement() calls. */
    private static int $silencedAcknowledgements = 0;

    public function __construct(
        private readonly BroadcastMenuChange $broadcast,
        private readonly RecordModelActivity $activity,
        private readonly RlsManager $rls,
    ) {}

    /**
     * Runs menu writes made on behalf of another resource: the clients are
     * still told (broadcast), the author gets no "menu ..." acknowledgement.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $writes
     * @return TResult
     */
    public static function withoutAuthorAcknowledgement(Closure $writes): mixed
    {
        self::$silencedAcknowledgements++;

        try {
            return $writes();
        } finally {
            self::$silencedAcknowledgements--;
        }
    }

    public function created(Menu $menu): void
    {
        $this->notify($menu, 'created');
    }

    public function updated(Menu $menu): void
    {
        $this->notify($menu, 'updated');
    }

    public function deleted(Menu $menu): void
    {
        $this->notify($menu, 'deleted');
    }

    /**
     * @param  'created'|'updated'|'deleted'  $action
     */
    private function notify(Menu $menu, string $action): void
    {
        $author = auth()->user();
        $author = $author instanceof User ? $author : null;
        $acknowledge = $author !== null && self::$silencedAcknowledgements === 0;
        // Translated now, in the author's request locale.
        $message = __('menus.'.$action);

        DB::afterCommit(fn () => $this->rls->asService(function () use ($menu, $action, $author, $acknowledge, $message): void {
            $this->broadcast->execute($action, $author !== null ? (int) $author->id : 0);

            if ($acknowledge) {
                NotificationService::sendNotificationToUser($author, $message);
                $this->activity->execute($action, $menu, $author, $message);
            }
        }));
    }
}
