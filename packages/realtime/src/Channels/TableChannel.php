<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Channels;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use SupabaseLaravel\Realtime\Contracts\TableAccessAuthorizer;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;

/**
 * private-realtime.{table}: joinable for a published table only, when the
 * authorizer says the user may read the table. For a row-level table the
 * subscription (user, table, socket) is recorded so the listener knows whose
 * visibility to check; the changes then arrive on private-realtime.user.{id}.
 */
class TableChannel
{
    public function __construct(
        protected PublicationRegistry $registry,
        protected TableAccessAuthorizer $authorizer,
        protected SubscriptionStore $subscriptions,
        protected Request $request,
    ) {}

    public function join(Authenticatable $user, string $table): bool
    {
        $publication = $this->registry->find($table);

        if ($publication === null || ! $this->authorizer->canSubscribe($user, $publication)) {
            return false;
        }

        if ($publication->isRowLevel()) {
            $socketId = $this->request->input('socket_id');
            $id = $user->getAuthIdentifier();

            if (is_string($socketId) && $socketId !== '' && (is_int($id) || is_string($id))) {
                $this->subscriptions->record($id, $table, $socketId);
            }
        }

        return true;
    }
}
