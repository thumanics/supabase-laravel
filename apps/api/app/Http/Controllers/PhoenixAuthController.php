<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Broadcasting\PhoenixBroadcaster;
use App\Models\User;
use App\Services\Chat\PhoenixRealtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;

/**
 * POST /api/broadcasting/phoenix {channels: [...]}: what /broadcasting/auth
 * is to a Pusher client. The account asks for the channels it wants to
 * join; the answer is a short-lived token listing those it may join (the
 * usual channel callbacks decide), which the Phoenix server checks before
 * opening each private topic. Asked again whenever the list changes and
 * before the token ends.
 */
class PhoenixAuthController extends Controller
{
    public function __invoke(Request $request, PhoenixRealtime $phoenix): JsonResponse
    {
        if (! $phoenix->enabled()) {
            return new JsonResponse(['data' => ['enabled' => false]]);
        }

        $validated = $request->validate([
            'channels' => ['present', 'array', 'max:200'],
            'channels.*' => ['string', 'max:200'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $broadcaster = Broadcast::connection('phoenix');
        $granted = $broadcaster instanceof PhoenixBroadcaster
            ? $broadcaster->authorize($request, array_values($validated['channels']))
            : ['topics' => [], 'presence' => []];

        return new JsonResponse(['data' => [
            'enabled' => true,
            'url' => (string) config('chat.phoenix.ws_url'),
            'user_id' => $user->getKey(),
            'topics' => $granted['topics'],
            'presence' => (object) $granted['presence'],
        ] + $phoenix->tokenFor($user, $granted['topics'])]);
    }
}
