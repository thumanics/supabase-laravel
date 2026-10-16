<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use SupabaseLaravel\Realtime\Contracts\RoomAuthorizer;

/**
 * Default room rule: every verified, unblocked account may join every room
 * and is announced with the attributes of config('realtime.rooms.member').
 * Replace it (config realtime.rooms.authorizer) to restrict rooms, e.g. to
 * the members of a conversation.
 */
class AuthenticatedRoomAuthorizer implements RoomAuthorizer
{
    public function __construct(protected Repository $config) {}

    public function join(Authenticatable $user, string $room): array|false
    {
        if (! AccountState::isActive($user)) {
            return false;
        }

        $member = ['id' => $user->getAuthIdentifier()];

        /** @var list<string> $attributes */
        $attributes = (array) $this->config->get('realtime.rooms.member', ['id']);

        foreach ($attributes as $attribute) {
            $member[$attribute] = method_exists($user, 'getAttribute') ? $user->getAttribute($attribute) : null;
        }

        return $member;
    }
}
