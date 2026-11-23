<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Realtime\Broadcasts\BroadcastMessage;
use SupabaseLaravel\Realtime\Broadcasts\BroadcastStore;
use SupabaseLaravel\Realtime\Contracts\TopicAuthorizer;
use SupabaseLaravel\Realtime\Http\Requests\ReplayRequest;

/**
 * GET /realtime/v1/replay: Broadcast Replay. The messages of ONE private
 * channel sent from the database (realtime.send) and relayed since
 * `since`, for an account that may join that channel - the same rule as
 * the join, asked again here. A refused channel and an unknown one answer
 * the same 403.
 */
class ReplayController extends Controller
{
    public function __invoke(ReplayRequest $request, TopicAuthorizer $authorizer, BroadcastStore $store): JsonResponse
    {
        $channel = $request->channel();

        if (! $authorizer->allows($request, $channel)) {
            return new JsonResponse(['data' => null, 'error' => ['code' => 'forbidden', 'message' => 'This channel cannot be replayed by this account.']], 403);
        }

        $messages = $store->replay($channel, $request->since(), $request->limit($store->defaultReplayLimit()));

        return new JsonResponse([
            'data' => [
                'topic' => $channel,
                'messages' => array_map(static fn (BroadcastMessage $message): array => $message->toReplay(), $messages),
                'server_time' => Carbon::now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            ],
            'error' => null,
        ]);
    }
}
