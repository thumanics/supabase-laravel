<?php

/*
|--------------------------------------------------------------------------
| Chat (PROGRAMME.md, phase 10)
|--------------------------------------------------------------------------
|
| First module built on the platform bricks: rls (who reads what), realtime
| (outbox + Soketi), storage (attachments). Nothing here is infrastructure.
|
*/

return [

    'messages' => [
        // Longest text of a message, in characters.
        'max_length' => (int) env('CHAT_MESSAGE_MAX_LENGTH', 4000),
        // Messages returned by one page of history (and the hard ceiling).
        'page_size' => 50,
        'max_page_size' => 100,
        // Messages (new, edited) one account may send per minute.
        'rate_limit' => (int) env('CHAT_MESSAGE_RATE_LIMIT', 30),
    ],

    // Messages written on a device without a network (a client-chosen UUID v7 id).
    'offline' => [
        // Oldest a client id may be: a device can hold a message for the length of a session (30 days).
        'max_age_days' => (int) env('CHAT_OFFLINE_MAX_AGE_DAYS', 45),
    ],

    'channels' => [
        // Accounts added to a channel by one request.
        'max_invites' => 50,
    ],

    // Presence rooms of packages/realtime (App\Services\Chat\ChatRoomAuthorizer):
    // `chat-{channel id}` for the members of a channel, `chat-lobby` for
    // everybody online. No dot: a room name is one segment of a channel name.
    'room_prefix' => 'chat-',

    'attachments' => [
        // Private bucket of packages/storage; objects live under
        // `{channel id}/…` and are readable by the members of that channel.
        'bucket' => 'chat-attachments',
        'max_per_message' => 5,
        'max_size' => (int) env('CHAT_ATTACHMENT_MAX_SIZE', 10 * 1024 * 1024),
    ],

    'reactions' => [
        // Distinct emoji one message may carry.
        'max_per_message' => 20,
    ],

    'search' => [
        'min_length' => 2,
        'limit' => 30,
    ],

    /*
    | Supabase Realtime (Phoenix) for the messages: one emission per channel
    | room instead of one per member (App\Services\Chat\PhoenixRealtime,
    | compose in production/realtime-phoenix). Off by default: the chat then
    | only uses the Pusher path.
    |
    | `url`: where the API reaches the server (HTTP). `host`: the Host header
    | to send when that address does not start with the tenant name
    | (`realtime-dev.…`). `ws_url`: what the browser opens, e.g.
    | ws://realtime-dev.example.org:4000/socket - its first label must be the
    | tenant too. `jwt_secret`: the API_JWT_SECRET of the server.
    */
    'phoenix' => [
        'enabled' => (bool) env('CHAT_PHOENIX_ENABLED', false),
        'url' => env('CHAT_PHOENIX_URL', ''),
        'host' => env('CHAT_PHOENIX_HOST', ''),
        'ws_url' => env('CHAT_PHOENIX_WS_URL', ''),
        'jwt_secret' => env('CHAT_PHOENIX_JWT_SECRET', ''),
        'token_ttl' => (int) env('CHAT_PHOENIX_TOKEN_TTL', 600),
        'timeout' => (int) env('CHAT_PHOENIX_TIMEOUT', 3),
    ],
];
