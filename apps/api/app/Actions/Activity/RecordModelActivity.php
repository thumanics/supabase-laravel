<?php

declare(strict_types=1);

namespace App\Actions\Activity;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * One activity log entry (spatie/laravel-activitylog) for a row an
 * authenticated author created, updated, deleted, blocked or unblocked:
 * the author as causer, the row as subject, the acknowledgement message as
 * description, so that ActivityLogController lists it to the author.
 *
 * Called by the model observers (App\Observers\UserObserver,
 * App\Observers\MenuObserver) once the write is committed, under the service
 * role: activity_log has no INSERT policy for the requester's role. Formerly
 * written by UsersResource and MenuResource while rendering a write
 * response, which /rest/v1 never does, with the HTTP method as event and no
 * causer (rule 2 of the programme: no database write in a Resource).
 */
final class RecordModelActivity
{
    /**
     * @param  'created'|'updated'|'deleted'|'blocked'|'unblocked'|'invited'|'banned'|'unbanned'|'mfa_reset'|'sessions_revoked'  $event
     */
    public function execute(string $event, Model $subject, User $causer, string $description): void
    {
        activity()
            ->event($event)
            ->causedBy($causer)
            ->performedOn($subject)
            ->log($description);
    }
}
