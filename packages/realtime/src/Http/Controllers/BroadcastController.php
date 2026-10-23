<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use SupabaseLaravel\Realtime\Actions\BroadcastToRoom;
use SupabaseLaravel\Realtime\Http\Requests\BroadcastRequest;

/**
 * POST /realtime/v1/broadcast: server-side relay of a client message to a
 * room (https://supabase.com/docs/guides/realtime/broadcast#send-messages-using-rest-api).
 */
class BroadcastController extends Controller
{
    public function __invoke(BroadcastRequest $request, BroadcastToRoom $action): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        $message = $action->handle($user, $request->room(), $request->event(), $request->payload(), $request->socketId());

        return new JsonResponse([
            'data' => ['channel' => (string) $message->broadcastOn(), 'event' => $message->event],
            'error' => null,
        ], 202);
    }
}
