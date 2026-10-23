<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Rule deciding who joins presence-realtime.room.{room} (presence and
 * client-to-client broadcast). Returning an array admits the user and
 * publishes it as presence information to the other members; false refuses.
 *
 * Supabase decides the same with RLS policies on realtime.messages
 * (https://supabase.com/docs/guides/realtime/authorization).
 */
interface RoomAuthorizer
{
    /**
     * @return array<string, mixed>|false
     */
    public function join(Authenticatable $user, string $room): array|false;
}
