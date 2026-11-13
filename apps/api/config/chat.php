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
];
