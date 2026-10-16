<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Channels;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * private-realtime.user.{id}: the user's own channel, where the row-level
 * changes they may see are delivered. Nobody else can join it, so a change
 * broadcast there can only reach the user it was checked for.
 */
class UserChannel
{
    public function join(Authenticatable $user, string $id): bool
    {
        return (string) $user->getAuthIdentifier() === $id;
    }
}
