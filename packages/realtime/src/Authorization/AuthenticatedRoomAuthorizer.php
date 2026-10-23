<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;
use SupabaseLaravel\Realtime\Contracts\RoomAuthorizer;

/**
 * Default room rule, closed by default: a verified, unblocked account may
 * join the rooms listed in config('realtime.rooms.open') (exact names or
 * `*` patterns, e.g. `lobby`, `support-*`) and no other; with no rule
 * configured, no room at all. The member is announced with the attributes
 * of config('realtime.rooms.member'). Replace it (realtime.rooms.authorizer)
 * for a rule of your own, e.g. the members of a conversation.
 */
class AuthenticatedRoomAuthorizer implements RoomAuthorizer
{
    public function __construct(protected Repository $config) {}

    public function join(Authenticatable $user, string $room): array|false
    {
        if (! AccountState::isActive($user) || ! $this->isOpen($room)) {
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

    /**
     * Whether the room is declared open (realtime.rooms.open).
     */
    protected function isOpen(string $room): bool
    {
        /** @var array<int, mixed> $patterns */
        $patterns = (array) $this->config->get('realtime.rooms.open', []);

        foreach ($patterns as $pattern) {
            if (is_string($pattern) && $pattern !== '' && Str::is($pattern, $room)) {
                return true;
            }
        }

        return false;
    }
}
