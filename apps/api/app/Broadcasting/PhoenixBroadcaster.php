<?php

declare(strict_types=1);

namespace App\Broadcasting;

use App\Services\Chat\PhoenixRealtime;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\Broadcasters\UsePusherChannelConventions;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Laravel broadcaster for the Supabase Realtime (Phoenix) server
 * (BROADCAST_CONNECTION=phoenix): every event, notification and realtime
 * change the application broadcasts goes to that server instead of a Pusher
 * one. A channel keeps its Pusher-style name (`private-user.5`,
 * `presence-realtime.room.chat-…`) as the topic of the server.
 *
 * Authorization does not go through /broadcasting/auth: the server opens a
 * private topic to who holds a token listing it. authorize() runs the
 * usual channel callbacks (routes/channels.php, the room authorizers) and
 * says which of the asked channels the account may join; the token is
 * signed with that list (PhoenixAuthController) and a row policy on
 * realtime.messages checks it.
 */
class PhoenixBroadcaster extends Broadcaster
{
    use UsePusherChannelConventions;

    public function __construct(private readonly PhoenixRealtime $phoenix) {}

    /**
     * The channels of the list the signed-in account may join, and what the
     * presence channels say of it (the member info of a presence callback).
     *
     * @param  list<string>  $channels
     * @return array{topics: list<string>, presence: array<string, mixed>}
     */
    public function authorize(Request $request, array $channels): array
    {
        $topics = [];
        $presence = [];

        foreach (array_unique($channels) as $channel) {
            if (! $this->isGuardedChannel($channel)) {
                continue;
            }

            try {
                $result = $this->verifyUserCanAccessChannel($request, $this->normalizeChannelName($channel));
            } catch (AccessDeniedHttpException) {
                continue;
            }

            $topics[] = $channel;

            if (str_starts_with($channel, 'presence-')) {
                $presence[$channel] = $result;
            }
        }

        return ['topics' => $topics, 'presence' => $presence];
    }

    /**
     * Unused by the Phoenix clients (they ask PhoenixAuthController for a
     * token); kept so the standard /broadcasting/auth answers the same way.
     *
     * @param  Request  $request
     * @return array{topics: list<string>, presence: array<string, mixed>}
     */
    public function auth($request)
    {
        return $this->authorize($request, [(string) $request->input('channel_name')]);
    }

    /**
     * @param  Request  $request
     * @param  mixed  $result
     * @return mixed
     */
    public function validAuthenticationResponse($request, $result)
    {
        return $result;
    }

    /**
     * @param  array<int, mixed>  $channels
     * @param  string  $event
     * @param  array<string, mixed>  $payload
     */
    public function broadcast(array $channels, $event, array $payload = []): void
    {
        // `toOthers()`: the server has no "everybody but this socket"; the id
        // travels with the event and the client that sent it drops its own.
        $socket = Arr::pull($payload, 'socket');

        if ($socket !== null) {
            $payload['__socket'] = $socket;
        }

        $messages = [];

        foreach ($this->formatChannels($channels) as $channel) {
            $messages[] = [
                'topic' => $channel,
                'event' => $event,
                'payload' => $payload,
                'private' => $this->isGuardedChannel($channel),
            ];
        }

        if ($messages !== []) {
            $this->phoenix->send($messages);
        }
    }
}
