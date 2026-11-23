<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Contracts;

use Illuminate\Http\Request;

/**
 * Whether the account of the request may read a private channel: asked
 * before a replay hands out the messages it missed. It must be the same
 * decision as joining the channel, and closed by default.
 */
interface TopicAuthorizer
{
    /**
     * @param  string  $channel  full channel name (`private-…` / `presence-…`)
     */
    public function allows(Request $request, string $channel): bool;
}
