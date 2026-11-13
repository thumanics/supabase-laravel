<?php

declare(strict_types=1);

namespace App\Http\Controllers\Chat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\ChatRequest;
use App\Models\User;
use App\Services\Chat\PhoenixRealtime;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/chat/realtime: where the chat listens. `enabled: false` = the
 * Pusher path only; else the address of the Phoenix server, a short-lived
 * token for this account and the event the rooms carry.
 */
class RealtimeTokenController extends Controller
{
    public function __invoke(ChatRequest $request, PhoenixRealtime $phoenix): JsonResponse
    {
        if (! $phoenix->enabled()) {
            return new JsonResponse(['data' => ['enabled' => false]]);
        }

        /** @var User $user */
        $user = $request->user();

        return new JsonResponse(['data' => [
            'enabled' => true,
            'url' => (string) config('chat.phoenix.ws_url'),
            'event' => PhoenixRealtime::EVENT,
            'topic_prefix' => 'chat:',
        ] + $phoenix->tokenFor($user)]);
    }
}
